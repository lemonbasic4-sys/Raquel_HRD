<?php
$page_title = 'HR Account Authorization';
require_once '../includes/session-check.php';
checkRole(['Admin']);
require_once '../includes/functions.php';
require_once '../includes/staff-employee-access.php';

ensureStaffEmployeeAccessSchema($conn);

$access = ($_GET['access'] ?? '') === 'granted' ? 'granted' : 'all';
$search = trim((string) ($_GET['q'] ?? ''));
$returnUrl = BASE_URL . '/admin/staff-access.php?' . http_build_query([
    'access' => $access,
    'q' => $search,
]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $targetUserId = (int) ($_POST['user_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $adminId = (int) ($_SESSION['user_id'] ?? 0);

    $conn->begin_transaction();
    try {
        $uStmt = $conn->prepare("
            SELECT u.user_id, u.full_name, u.username, u.role, u.is_active, u.deleted_at,
                   COALESCE(u.account_hold, 0) AS account_hold,
                   e.employee_id, e.is_active AS emp_active, e.deleted_at AS emp_deleted_at
            FROM users u
            LEFT JOIN employees e ON e.employee_id = u.employee_id
            WHERE u.user_id = ? AND u.role IN ('HR Staff', 'HR Supervisor', 'HR Manager')
            FOR UPDATE
        ");
        $uStmt->bind_param('i', $targetUserId);
        $uStmt->execute();
        $target = $uStmt->get_result()->fetch_assoc();
        $uStmt->close();

        if (!$target) {
            throw new DomainException('Selected HR account was not found.');
        }

        if ($action === 'grant') {
            $eligible = (int) $target['is_active'] === 1
                && $target['deleted_at'] === null
                && (int) $target['account_hold'] === 0
                && ($target['employee_id'] === null || ((int) $target['emp_active'] === 1 && $target['emp_deleted_at'] === null));

            if (!$eligible) {
                throw new DomainException('Only active, unlocked HR accounts can be authorized.');
            }

            $gStmt = $conn->prepare("
                INSERT INTO staff_employee_access (user_id, granted_by, granted_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE granted_by = VALUES(granted_by), granted_at = NOW()
            ");
            $gStmt->bind_param('ii', $targetUserId, $adminId);
            $gStmt->execute();
            $gStmt->close();

            if (function_exists('createNotification')) {
                createNotification(
                    $conn,
                    $targetUserId,
                    'Evaluation Consolidation Access Granted',
                    'System Admin has granted your account access to Evaluation Consolidation.',
                    BASE_URL . '/' . ['HR Staff' => 'staff', 'HR Supervisor' => 'supervisor', 'HR Manager' => 'manager'][$target['role']] . '/evaluation-consolidation.php'
                );
            }
        } elseif ($action === 'revoke') {
            $rStmt = $conn->prepare("DELETE FROM staff_employee_access WHERE user_id = ?");
            $rStmt->bind_param('i', $targetUserId);
            $rStmt->execute();
            $rStmt->close();

            if (function_exists('createNotification')) {
                createNotification(
                    $conn,
                    $targetUserId,
                    'Evaluation Consolidation Access Revoked',
                    'System Admin has revoked your access to Evaluation Consolidation.',
                    BASE_URL . '/' . ['HR Staff' => 'staff', 'HR Supervisor' => 'supervisor', 'HR Manager' => 'manager'][$target['role']] . '/dashboard.php'
                );
            }
        } else {
            throw new DomainException('Unknown access action.');
        }

        logAudit(
            $conn,
            $adminId,
            'UPDATE',
            'staff_employee_access',
            $targetUserId,
            "HR account authorization: {$action} for {$target['full_name']} ({$target['username']})"
        );
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        if ($error instanceof DomainException) {
            redirectWith($returnUrl, 'warning', $error->getMessage());
        }
        throw $error;
    }

    $msg = $action === 'grant'
        ? "Authorized {$target['full_name']} to access Evaluation Consolidation."
        : "Revoked Evaluation Consolidation access for {$target['full_name']}.";
    redirectWith($returnUrl, 'success', $msg);
}

$sql = "
    SELECT u.user_id, u.username, u.full_name, u.role, u.is_active, u.deleted_at,
           COALESCE(u.account_hold, 0) AS account_hold,
           e.employee_id, e.employee_code, e.first_name, e.last_name, e.job_title, e.profile_picture,
           e.is_active AS emp_active, e.deleted_at AS emp_deleted_at,
           b.branch_name, d.department_name,
           a.granted_at,
           g.full_name AS granted_by_name
    FROM users u
    LEFT JOIN employees e ON e.employee_id = u.employee_id
    LEFT JOIN branches b ON b.branch_id = COALESCE(e.branch_id, u.branch_id)
    LEFT JOIN departments d ON d.department_id = e.department_id
    LEFT JOIN staff_employee_access a ON a.user_id = u.user_id
    LEFT JOIN users g ON g.user_id = a.granted_by
    WHERE u.role IN ('HR Staff', 'HR Supervisor', 'HR Manager')
      AND (a.user_id IS NOT NULL OR u.deleted_at IS NULL)
";

$params = [];
$types = '';
if ($access === 'granted') {
    $sql .= " AND a.user_id IS NOT NULL";
}
if ($search !== '') {
    $sql .= " AND (u.full_name LIKE ? OR u.username LIKE ? OR COALESCE(e.employee_code, '') LIKE ? OR COALESCE(b.branch_name, '') LIKE ?)";
    $like = '%' . $search . '%';
    $params = [$like, $like, $like, $like];
    $types = 'ssss';
}
$sql .= " ORDER BY (a.user_id IS NOT NULL) DESC, u.full_name ASC, u.user_id ASC";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$staffList = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$grantedCount = 0;
foreach ($staffList as $row) {
    if (!empty($row['granted_at'])) {
        $grantedCount++;
    }
}

require_once '../includes/header.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin-member-directory.css">
<div class="admin-members-page">
    <div class="page-hero fadeup">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-3">
            <div>
                <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">System Admin · Access Management</div>
                <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-user-shield me-2" style="color:var(--primary-light);"></i>HR Account Authorization</h4>
            </div>
            <div class="text-white-50 small">
                <i class="fas fa-user-check me-1"></i><?= $grantedCount ?> authorized · View-only by default
            </div>
        </div>
        <p class="text-white-50 small mb-0">
            <i class="fas fa-info-circle me-1"></i>Authorize individual HR Staff, HR Supervisor, and HR Manager accounts to access Evaluation Consolidation.
        </p>
    </div>

    <div class="content-card members-card fadeup-1">
        <div class="card-header">
            <div>
                <h5 class="mb-0"><i class="fas fa-users-cog me-2"></i>HR Accounts</h5>
                <div class="text-muted small mt-1">Authorized HR Staff can also submit employee additions and profile changes for HR Manager approval.</div>
            </div>
            <span class="member-count"><i class="fas fa-users"></i><?= count($staffList) ?> <?= count($staffList) === 1 ? 'account' : 'accounts' ?></span>
        </div>

        <div class="admin-member-toolbar">
            <form method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                <input type="search" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search name, username, branch..." style="min-width:220px;">
                <select class="form-select form-select-sm" name="access" aria-label="Filter by authorization" onchange="this.form.submit()">
                    <option value="all" <?= $access === 'all' ? 'selected' : '' ?>>All HR accounts</option>
                    <option value="granted" <?= $access === 'granted' ? 'selected' : '' ?>>Authorized only</option>
                </select>
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                <?php if ($search !== '' || $access !== 'all'): ?>
                    <a href="<?= BASE_URL ?>/admin/staff-access.php" class="btn btn-sm btn-outline-secondary">Reset</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="card-body p-0">
            <?php if (empty($staffList)): ?>
                <p class="text-center text-muted py-4 mb-0">
                    <?= $access === 'granted' ? 'No HR accounts have been granted consolidation access yet.' : 'No HR accounts match your search.' ?>
                </p>
            <?php else: ?>
                <div class="table-responsive d-none d-md-block">
                    <table class="table table-hover members-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>HR account</th>
                                <th>Branch / Position</th>
                                <th>Access Level</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($staffList as $i => $staff):
                                $isGranted = !empty($staff['granted_at']);
                                $isEligible = (int) $staff['is_active'] === 1
                                    && $staff['deleted_at'] === null
                                    && (int) $staff['account_hold'] === 0
                                    && ($staff['employee_id'] === null || ((int) $staff['emp_active'] === 1 && $staff['emp_deleted_at'] === null));
                                $displayName = !empty($staff['last_name'])
                                    ? ($staff['last_name'] . ', ' . $staff['first_name'])
                                    : ($staff['full_name'] ?: $staff['username']);
                                $idLabel = !empty($staff['employee_code']) ? $staff['employee_code'] : ('@' . $staff['username']);
                            ?>
                            <tr>
                                <td><strong><?= $i + 1 ?></strong></td>
                                <td>
                                    <div class="member-identity">
                                        <img src="<?= e(getEmployeeAvatar($staff['profile_picture'] ?? null)) ?>" alt="">
                                        <div>
                                            <div class="member-name"><?= e($displayName) ?></div>
                                            <div class="member-id"><i class="fas fa-id-badge me-1"></i><?= e($idLabel) ?> ? <?= e($staff['role']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="small fw-semibold"><?= e($staff['branch_name'] ?: 'All / Unassigned') ?></div>
                                    <div class="text-muted" style="font-size:.75rem;"><?= e($staff['job_title'] ?: $staff['role']) ?></div>
                                </td>
                                <td>
                                    <?php if ($isGranted): ?>
                                        <span class="badge rounded-pill bg-success"><i class="fas fa-check-circle me-1"></i>Authorized</span>
                                        <div class="text-muted mt-1" style="font-size:.7rem;">
                                            Granted <?= e(formatDate($staff['granted_at'])) ?>
                                            <?php if (!empty($staff['granted_by_name'])): ?>by <?= e($staff['granted_by_name']) ?><?php endif; ?>
                                        </div>
                                    <?php elseif ($isEligible): ?>
                                        <span class="badge rounded-pill bg-light text-dark border"><i class="fas fa-eye me-1"></i>No consolidation access</span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill bg-secondary"><i class="fas fa-ban me-1"></i>Inactive / On Hold</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <?php if ($isGranted || $isEligible): ?>
                                        <form method="post" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $staff['user_id'] ?>">
                                            <?php if ($isGranted): ?>
                                                <button type="submit" name="action" value="revoke" class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('Revoke authorization for this account?')">
                                                    Revoke access
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-sm btn-outline-success"
                                                    data-bs-toggle="modal" data-bs-target="#grantStaffAccessModal"
                                                    data-user-id="<?= (int) $staff['user_id'] ?>"
                                                    data-staff-name="<?= e($displayName) ?>"
                                                    data-staff-id="<?= e($idLabel) ?>">
                                                    Grant access
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="mobile-list-view d-block d-md-none">
                    <div class="student-list">
                        <?php foreach ($staffList as $staff):
                            $isGranted = !empty($staff['granted_at']);
                            $isEligible = (int) $staff['is_active'] === 1
                                && $staff['deleted_at'] === null
                                && (int) $staff['account_hold'] === 0
                                && ($staff['employee_id'] === null || ((int) $staff['emp_active'] === 1 && $staff['emp_deleted_at'] === null));
                            $displayName = !empty($staff['last_name'])
                                ? ($staff['last_name'] . ', ' . $staff['first_name'])
                                : ($staff['full_name'] ?: $staff['username']);
                            $idLabel = !empty($staff['employee_code']) ? $staff['employee_code'] : ('@' . $staff['username']);
                        ?>
                        <div class="student-item">
                            <div class="student-avatar">
                                <img class="avatar-img" src="<?= e(getEmployeeAvatar($staff['profile_picture'] ?? null)) ?>" alt="">
                            </div>
                            <div class="student-info">
                                <div class="student-name"><?= e($displayName) ?></div>
                                <div class="student-meta"><?= e($idLabel) ?> · <?= e($staff['branch_name'] ?: 'Unassigned') ?></div>
                                <div class="student-meta">
                                    <?php if ($isGranted): ?>
                                        <span class="badge rounded-pill bg-success">Authorized</span>
                                    <?php elseif ($isEligible): ?>
                                        <span class="badge rounded-pill bg-light text-dark border">No consolidation access</span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill bg-secondary">Inactive / Hold</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="ms-auto text-end">
                                <?php if ($isGranted || $isEligible): ?>
                                    <form method="post">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="user_id" value="<?= (int) $staff['user_id'] ?>">
                                        <?php if ($isGranted): ?>
                                            <button type="submit" name="action" value="revoke" class="btn btn-sm btn-outline-danger">Revoke</button>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm btn-outline-success"
                                                data-bs-toggle="modal" data-bs-target="#grantStaffAccessModal"
                                                data-user-id="<?= (int) $staff['user_id'] ?>"
                                                data-staff-name="<?= e($displayName) ?>"
                                                data-staff-id="<?= e($idLabel) ?>">
                                                Grant
                                            </button>
                                        <?php endif; ?>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="grantStaffAccessModal" tabindex="-1" aria-labelledby="grantStaffAccessTitle" aria-describedby="grantStaffAccessNote">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrfField() ?>
            <input type="hidden" name="user_id" id="grantStaffUserId">
            <div class="modal-header">
                <h5 class="modal-title" id="grantStaffAccessTitle"><i class="fas fa-user-shield me-2 text-success" aria-hidden="true"></i>Grant HR Account Authorization?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="fw-bold" id="grantStaffName"></div>
                <div class="small text-muted mb-3" id="grantStaffId"></div>
                <p id="grantStaffAccessNote" class="mb-0">
                    This account will gain access to Evaluation Consolidation. HR Staff will also be able to submit employee additions and profile changes for HR Manager approval.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success" name="action" value="grant">Grant access</button>
            </div>
        </form>
    </div>
</div>

<script>
document.getElementById('grantStaffAccessModal')?.addEventListener('show.bs.modal', function (event) {
    const trigger = event.relatedTarget;
    if (!trigger) return;
    document.getElementById('grantStaffUserId').value = trigger.dataset.userId || '';
    document.getElementById('grantStaffName').textContent = trigger.dataset.staffName || '';
    document.getElementById('grantStaffId').textContent = trigger.dataset.staffId || '';
});
</script>

<?php require_once '../includes/footer.php'; ?>
