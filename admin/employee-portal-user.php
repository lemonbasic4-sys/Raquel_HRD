<?php
$page_title = 'Employee Portal Account';
require_once '../includes/session-check.php';
checkRole(['Admin']);
require_once '../includes/functions.php';
$passwordRules = passwordPolicyRules($conn);
ensureUserAccountSecuritySchema($conn);

$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$dept = isset($_GET['department']) ? (int)$_GET['department'] : 0;
if ($user_id <= 0) {
    redirectWith(BASE_URL . '/admin/employee-accounts.php?page=' . $page . ($dept > 0 ? '&department=' . $dept : ''), 'danger', 'Invalid portal user ID.');
}

// Grab and clear any pending credential slip
$new_creds = $_SESSION['new_employee_credentials'] ?? null;
unset($_SESSION['new_employee_credentials']);

// Fetch user + employee details
$stmt = $conn->prepare("
    SELECT
        u.archive_reset_required, u.password_hash, EXISTS(SELECT 1 FROM employee_archives a WHERE a.employee_id=u.employee_id) AS archived, u.user_id, u.employee_id, u.username, u.email, u.full_name, u.role, u.is_active, u.account_hold, u.account_hold_reason, u.portal_login_failures, u.created_at,
        e.is_active AS employee_active, e.employee_code, e.first_name, e.last_name, e.job_title, e.profile_picture,
        b.branch_name
    FROM users u
    LEFT JOIN employees e ON u.employee_id = e.employee_id
    LEFT JOIN branches b ON e.branch_id = b.branch_id
    WHERE u.user_id = ?
    LIMIT 1
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    redirectWith(BASE_URL . '/admin/employee-accounts.php?page=' . $page . ($dept > 0 ? '&department=' . $dept : ''), 'danger', 'Portal user not found.');
}

// This page is exclusively for non-HR employees using a dedicated Employee role account
if (($user['role'] ?? '') !== 'Employee') {
    redirectWith(
        BASE_URL . '/admin/users.php?search=' . urlencode($user['username'] ?? ''),
        'info',
        'This employee uses an HR account for portal access. Manage it in User Management.'
    );
}

if (empty($user['employee_id'])) {
    redirectWith(BASE_URL . '/admin/employee-accounts.php?page=' . $page . ($dept > 0 ? '&department=' . $dept : ''), 'danger', 'This portal account is not linked to an employee record.');
}

// ── Handle delete & update ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_portal_user') {
    $confirm = (string)($_POST['confirm_delete'] ?? '');
    if ($confirm !== 'DELETE') {
        redirectWith(
            BASE_URL . "/admin/employee-portal-user.php?user_id=$user_id&page=$page" . ($dept > 0 ? "&department=$dept" : ""),
            'danger',
            'Deletion not confirmed. Type DELETE to confirm.'
        );
    }

    $del = $conn->prepare("DELETE FROM users WHERE user_id = ? AND role = 'Employee' LIMIT 1");
    $del->bind_param("i", $user_id);

    if ($del->execute()) {
        $del->close();
        logAudit($conn, $_SESSION['user_id'], 'DELETE', 'User', $user_id, "Deleted Employee Portal account: {$user['username']}");
        notifyOtherAdmins($conn, (int) $_SESSION['user_id'], 'Employee Portal Account Deleted',
            "An administrator deleted Employee Portal account {$user['username']}.", BASE_URL . '/admin/employee-accounts.php', 'portal');
        redirectWith(BASE_URL . '/admin/employee-accounts.php?page=' . $page . ($dept > 0 ? '&department=' . $dept : ''), 'success', "Employee Portal account '{$user['username']}' deleted successfully.");
    }

    $del->close();
    redirectWith(BASE_URL . "/admin/employee-portal-user.php?user_id=$user_id&page=$page" . ($dept > 0 ? "&department=$dept" : ""), 'danger', 'Failed to delete portal account. Please try again.');
}

// ── Handle update ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new_username = trim($_POST['username'] ?? '');
    $new_password = (string)($_POST['password'] ?? '');
    $confirm_password = (string)($_POST['confirm_password'] ?? '');
    $is_active = !empty($user['employee_active']) && isset($_POST['is_active']) ? 1 : 0;

    if ($user['archived'] || ($user['archive_reset_required'] && ($new_password === '' || password_verify($new_password, $user['password_hash'])))) {
        redirectWith(BASE_URL . '/admin/employee-portal-user.php?user_id=' . $user_id, 'warning', $user['archived'] ? 'Restore the employee before updating credentials.' : 'Enter a new password to restore portal access.');
    }
    $errors = [];
    if ($new_username === '') {
        $errors[] = 'Username is required.';
    }

    if ($new_password !== '' && ($policyError = passwordPolicyError($new_password, $passwordRules)) !== '') {
        $errors[] = $policyError;
    }
    if ($new_password !== $confirm_password) {
        $errors[] = 'New passwords do not match.';
    }

    if ($is_active && $new_password === '' && (int)$user['portal_login_failures'] >= 9) {
        $errors[] = 'Set a new password to reactivate this account.';
    }

    // Unique username (global)
    if (empty($errors)) {
        $dup = $conn->prepare("SELECT user_id FROM users WHERE username = ? AND user_id <> ? LIMIT 1");
        $dup->bind_param("si", $new_username, $user_id);
        $dup->execute();
        if ($dup->get_result()->num_rows > 0) {
            $errors[] = 'Username already exists.';
        }
        $dup->close();
    }

    if (!empty($errors)) {
        redirectWith(BASE_URL . "/admin/employee-portal-user.php?user_id=$user_id&page=$page" . ($dept > 0 ? "&department=$dept" : ""), 'danger', implode(' ', $errors));
    }

    if ($new_password !== '') {
        $hash = password_hash($new_password, PASSWORD_DEFAULT);
        $upd = $conn->prepare("UPDATE users u JOIN employees e ON e.employee_id=u.employee_id SET u.username=?, u.is_active=IF(e.is_active=1, ?, 0), password_hash=?, archive_reset_required=0, portal_login_failures=0, portal_locked_until=NULL, account_hold=0, account_hold_reason=NULL, account_hold_at=NULL, account_hold_movement_id=NULL WHERE u.user_id=?");
        $upd->bind_param("sisi", $new_username, $is_active, $hash, $user_id);
    } else {
        $upd = $conn->prepare("UPDATE users u JOIN employees e ON e.employee_id=u.employee_id SET u.username=?, u.is_active=IF(e.is_active=1, ?, 0) WHERE u.user_id=?");
        $upd->bind_param("sii", $new_username, $is_active, $user_id);
    }

    if ($upd->execute()) {
        logAudit($conn, $_SESSION['user_id'], 'UPDATE', 'User', $user_id, "Updated Employee Portal account: {$user['username']} → {$new_username}");
        if ($new_password !== '') logAudit($conn, $_SESSION['user_id'], 'CHANGE_PASSWORD', 'User', $user_id, 'Administrator reset an Employee Portal password.');
        if ((int) ($user['is_active'] ?? 0) !== $is_active) {
            logAudit($conn, $_SESSION['user_id'], 'UPDATE', 'User', $user_id, 'Changed Employee Portal account status.',
                ['previous_value' => (int) $user['is_active'] ? 'Active' : 'Inactive', 'new_value' => $is_active ? 'Active' : 'Inactive']);
        }
        notifyOtherAdmins($conn, (int) $_SESSION['user_id'], 'Employee Portal Account Updated',
            "An administrator updated Employee Portal account {$new_username}.", BASE_URL . '/admin/employee-portal-user.php?user_id=' . $user_id, 'portal');
        if ($new_password !== '') {
            $_SESSION['new_employee_credentials'] = [
                'username'  => $new_username,
                'password'  => $new_password,
                'full_name' => $user['full_name'] ?? (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
            ];
        }
        redirectWith(BASE_URL . "/admin/employee-portal-user.php?user_id=$user_id&page=$page" . ($dept > 0 ? "&department=$dept" : ""), 'success', 'Employee Portal account updated successfully.');
    } else {
        redirectWith(BASE_URL . "/admin/employee-portal-user.php?user_id=$user_id&page=$page" . ($dept > 0 ? "&department=$dept" : ""), 'danger', 'Failed to update portal account. Please try again.');
    }
}

require_once '../includes/header.php';
?>

<?php if ($new_creds): ?>
<!-- Credential Slip Modal -->
<div class="modal fade portal-account-popup" id="credentialSlipModal" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-dialog-centered" style="max-width: 380px;">
    <div class="modal-content creds-modal-content">
      <div class="creds-modal-header">
        <div class="creds-icon-ring">
          <i class="fas fa-shield-alt"></i>
        </div>
        <h5 class="modal-title">Employee Credentials</h5>
      </div>
      <div class="modal-body text-center px-4 pt-3 pb-4">
        <p class="text-muted small mb-1">Account updated for:</p>
        <h5 class="fw-bold mb-3" style="color: var(--primary-blue);"><?php echo e($new_creds['full_name']); ?></h5>
        
        <div class="creds-card-box">
          <div class="creds-field-group">
            <div class="creds-field-label">Username</div>
            <div class="creds-input-wrapper">
              <div class="creds-value-display" id="display_username"><?php echo e($new_creds['username']); ?></div>
              <button type="button" class="creds-copy-btn" onclick="copyCredValue(this, '<?php echo e(addslashes($new_creds['username'])); ?>')" title="Copy Username">
                <i class="far fa-copy"></i>
              </button>
            </div>
          </div>
          
          <div class="creds-field-group">
            <div class="creds-field-label">Temporary Password</div>
            <div class="creds-input-wrapper">
              <div class="creds-value-display" id="display_password"><?php echo e($new_creds['password']); ?></div>
              <button type="button" class="creds-copy-btn" onclick="copyCredValue(this, '<?php echo e(addslashes($new_creds['password'])); ?>')" title="Copy Password">
                <i class="far fa-copy"></i>
              </button>
            </div>
          </div>
        </div>

        <div class="creds-warning-callout mb-3">
          <i class="fas fa-exclamation-circle"></i>
          <div>Save and hand these credentials securely to the employee. This slip will not be shown again.</div>
        </div>
        
        <button type="button" class="btn btn-primary w-100 py-2.5 mt-2 fw-bold" style="border-radius: 10px; background: linear-gradient(135deg, var(--primary-blue), var(--primary-dark)); border: none;" data-bs-dismiss="modal">
          I've Noted the Credentials
        </button>
      </div>
    </div>
  </div>
</div>
<script>
function copyCredValue(btn, text) {
    navigator.clipboard.writeText(text).then(() => {
        const icon = btn.querySelector('i');
        icon.className = 'fas fa-check';
        btn.classList.add('copied');
        setTimeout(() => {
            icon.className = 'far fa-copy';
            btn.classList.remove('copied');
        }, 1500);
    });
}
document.addEventListener('DOMContentLoaded', () => new bootstrap.Modal(document.getElementById('credentialSlipModal')).show());
</script>
<?php endif; ?>

<!-- ═══════════════════════════════════════════
     Page Header
═══════════════════════════════════════════ -->
<style>
    .admin-portal-user-page { max-width:1100px; margin:0 auto; }
    .admin-portal-user-page .page-hero { position:relative; overflow:hidden; padding:1rem 1.25rem; margin-bottom:1rem; }
    .admin-portal-user-page .portal-hero-top { display:flex; justify-content:space-between; align-items:center; gap:1rem; margin-bottom:.75rem; }
    .admin-portal-user-page .portal-back { display:inline-flex; align-items:center; gap:.4rem; color:rgba(255,255,255,.9); font-size:.78rem; font-weight:700; text-decoration:none; }
    .admin-portal-user-page .portal-status { display:inline-flex; align-items:center; gap:.4rem; padding:.35rem .65rem; color:#fff; background:rgba(255,255,255,.12); border-radius:999px; font-size:.72rem; font-weight:700; }
    .admin-portal-user-page .epu-avatar { width:54px; height:54px; border:3px solid rgba(255,255,255,.5); }
    .admin-portal-user-page .epu-hero-name { font-size:1.18rem !important; }
    .admin-portal-user-page .epu-hero-role { margin-bottom:0 !important; }
    .admin-portal-user-page .epu-form-card { border:1px solid #e2eae0; border-radius:14px; box-shadow:0 7px 22px rgba(29,63,31,.06); }
    .admin-portal-user-page .epu-form-card-header { display:block; padding:1rem 1.2rem .25rem; background:#fff; border:0; }
    .admin-portal-user-page .epu-form-card-title { font-size:1.05rem; }
    .admin-portal-user-page .epu-form-card-body { padding:.5rem 1.2rem 1.1rem; }
    .admin-portal-user-page .epu-fields { max-width:760px; }
    .admin-portal-user-page .epu-field { margin-bottom:.85rem; }
    .admin-portal-user-page .epu-field-label { margin-bottom:.3rem; font-size:.75rem; text-transform:none; letter-spacing:0; color:#203123; }
    .admin-portal-user-page .epu-form-control { width:100%; min-height:39px; padding:.5rem .7rem; border:1px solid #cbd5e1 !important; border-radius:7px; font-size:.86rem; }
    .admin-portal-user-page .epu-form-control:focus { border-color:#2e6f18 !important; box-shadow:0 0 0 3px rgba(46,111,24,.12) !important; }
    .epu-password-field { position:relative; }
    .admin-portal-user-page .epu-password-field input { padding-right:2.8rem; }
    .epu-password-toggle {
        position:absolute;
        inset:0 0 0 auto;
        width:2.65rem;
        border:0;
        background:transparent;
        color:#506253;
    }
    .admin-portal-user-page .epu-field-hint { margin-top:.25rem; font-size:.7rem; }
    .admin-portal-user-page .epu-switch-row { margin-top:1rem; padding:.75rem .9rem; background:#f2f8f1; border:0; border-radius:9px; }
    .admin-portal-user-page .epu-switch-info { gap:0; }
    .admin-portal-user-page .epu-form-actions { justify-content:space-between; align-items:center; margin-top:1rem; padding-top:.9rem; }
    .admin-portal-user-page .epu-primary-actions { display:flex; gap:.6rem; }
    .admin-portal-user-page .epu-btn-delete { padding:8px 13px; font-size:.78rem; }
    @media (max-width:767.98px) {
        .admin-portal-user-page .page-hero { padding:1rem; }
        .admin-portal-user-page .portal-hero-top { align-items:flex-start; }
        .admin-portal-user-page .epu-form-card-body { padding:.9rem; }
        .admin-portal-user-page .epu-form-actions { align-items:stretch; flex-direction:column-reverse; }
        .admin-portal-user-page .epu-primary-actions { justify-content:flex-end; }
    }
</style>
<!-- ═══════════════════════════════════════════
     Profile Hero Card
═══════════════════════════════════════════ -->
<div class="admin-portal-user-page">
<div class="page-hero fadeup">
    <div class="portal-hero-top">
        <a href="<?php echo BASE_URL; ?>/admin/employee-accounts.php?page=<?php echo $page; ?><?php echo $dept > 0 ? '&department=' . $dept : ''; ?>" class="portal-back"><i class="fas fa-arrow-left"></i>Portal accounts</a>
        <span class="portal-status"><i class="fas fa-<?php echo !empty($user['is_active']) ? 'check-circle' : 'ban'; ?>"></i><?php echo !empty($user['is_active']) ? 'Account active' : 'Account inactive'; ?></span>
    </div>
    <div class="d-flex align-items-center gap-3">
        <div class="epu-avatar-wrap">
            <img src="<?php echo getEmployeeAvatar($user['profile_picture']); ?>"
                 alt="Profile" class="epu-avatar">
            <span class="epu-avatar-dot <?php echo !empty($user['is_active']) ? 'online' : 'offline'; ?>"></span>
        </div>
        <div class="epu-hero-info">
            <div style="color:#f3cf62;font-size:.68rem;font-weight:750;letter-spacing:.09em;text-transform:uppercase;margin-bottom:.2rem;">Employee Portal Account</div>
            <h3 class="epu-hero-name" style="color: #ffffff; font-weight: 800; font-size: 1.35rem; margin: 0 0 4px;"><?php echo e($user['last_name'] . ', ' . $user['first_name']); ?></h3>
            <p class="epu-hero-role" style="color: rgba(255,255,255,0.75); font-size: 0.85rem; margin: 0;"><?php echo e($user['job_title'] ?? 'Employee'); ?></p>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════
     Edit Credentials Card
═══════════════════════════════════════════ -->
<div class="epu-form-card fadeup-1">
    <div class="epu-form-card-header">
        <div>
            <h6 class="epu-form-card-title">Portal Credentials</h6>
            <p class="epu-form-card-subtitle">Update the employee's portal login credentials<?= !empty($user['employee_active']) ? ' and account status' : '' ?>.</p>
        </div>
    </div>
    <div class="epu-form-card-body">
        <?php if ($user['archive_reset_required'] || $user['archived']): ?>
        <div class="alert alert-warning"><?= $user['archived'] ? 'Archived employee. Restore the profile before resetting credentials.' : 'Portal access is blocked until an administrator assigns a new password.' ?></div>
        <?php endif; ?>
        <form method="POST" id="updatePortalForm">
            <?php echo csrfField(); ?>
            <div class="epu-fields">
                <div class="epu-field">
                    <label class="epu-field-label" for="portal_username">Portal Username</label>
                    <input type="text" class="epu-form-control" name="username" id="portal_username"
                           value="<?php echo e($user['username']); ?>" required>
                    <div class="epu-field-hint">The username used to log in to the employee portal.</div>
                </div>

                <div class="epu-field">
                    <label class="epu-field-label" for="portal_password">New Password</label>
                    <div class="epu-password-field">
                        <input type="password" class="epu-form-control" name="password" id="portal_password"
                                autocomplete="new-password">
                        <button type="button" class="epu-password-toggle" aria-controls="portal_password"
                                aria-label="Show new password" aria-pressed="false">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="epu-field-hint">New password requires <?= e(implode(", ", array_keys($passwordRules))) ?>. Leave blank to keep the current password.</div>
                </div>

                <div class="epu-field">
                    <label class="epu-field-label" for="portal_confirm_password">Confirm Password</label>
                    <div class="epu-password-field">
                        <input type="password" class="epu-form-control" name="confirm_password" id="portal_confirm_password"
                                autocomplete="new-password">
                        <button type="button" class="epu-password-toggle" aria-controls="portal_confirm_password"
                                aria-label="Show password confirmation" aria-pressed="false">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="epu-field-hint">Re-enter the new password to confirm.</div>
                </div>
            </div>

            <?php if (!empty($user['employee_active'])): ?>
            <div class="epu-switch-row">
                <div class="epu-switch-info">
                    <div>
                        <div class="epu-switch-label">Account Status</div>
                        <div class="epu-switch-desc">Disable to block portal login without deleting the account</div>
                    </div>
                </div>
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="isActive" name="is_active"
                           <?php echo !empty($user['is_active']) ? 'checked' : ''; ?> style="width:2.5em;height:1.4em;cursor:pointer;">
                    <label class="form-check-label visually-hidden" for="isActive">Account is active</label>
                </div>
            </div>

            <?php endif; ?>

            <div class="epu-form-actions">
                <button type="button" class="epu-btn-delete" data-bs-toggle="modal" data-bs-target="#deletePortalModal">Delete Account</button>
                <div class="epu-primary-actions">
                    <a href="<?php echo BASE_URL; ?>/admin/employee-accounts.php?page=<?php echo $page; ?><?php echo $dept > 0 ? '&department=' . $dept : ''; ?>" class="epu-btn-cancel">Cancel</a>
                    <button type="submit" class="epu-btn-save">Save Changes</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════
     Danger Zone Card
═══════════════════════════════════════════ -->
<!-- ═══════════════════════════════════════════
     Delete Confirmation Modal
═══════════════════════════════════════════ -->
<div class="modal fade" id="deletePortalModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width:420px;">
    <div class="modal-content epu-delete-modal-content">
      <div class="epu-delete-modal-header">
        <div class="epu-delete-modal-icon"><i class="fas fa-trash-alt"></i></div>
        <h5 class="epu-delete-modal-title">Delete Portal Account</h5>
        <p class="epu-delete-modal-sub">This action cannot be undone.</p>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" style="position:absolute;top:16px;right:18px;"></button>
      </div>
      <div class="epu-delete-modal-body">
        <div class="epu-delete-target-card">
            <div class="epu-delete-target-avatar">
                <img src="<?php echo getEmployeeAvatar($user['profile_picture']); ?>" alt="">
            </div>
            <div>
                <div class="epu-delete-target-name"><?php echo e($user['last_name'] . ', ' . $user['first_name']); ?></div>
                <div class="epu-delete-target-user"><i class="fas fa-at me-1"></i><?php echo e($user['username']); ?></div>
            </div>
        </div>

        <label class="epu-delete-confirm-label">
            Type <strong>DELETE</strong> to confirm
        </label>
        <input type="text" class="epu-delete-confirm-input" id="confirm_delete"
               form="deletePortalForm" name="confirm_delete" autocomplete="off"
               placeholder="DELETE">
      </div>
      <div class="epu-delete-modal-footer">
        <button type="button" class="epu-btn-cancel" data-bs-dismiss="modal">
            <i class="fas fa-times me-2"></i>Cancel
        </button>
        <form method="POST" id="deletePortalForm" class="d-inline">
          <?php echo csrfField(); ?>
          <input type="hidden" name="action" value="delete_portal_user">
          <button type="submit" class="epu-btn-delete-confirm">
            <i class="fas fa-trash-alt me-2"></i>Delete Account
          </button>
        </form>
      </div>
    </div>
  </div>
</div>

</div>
<script>
document.querySelectorAll('.epu-password-toggle').forEach(button => {
    const input = document.getElementById(button.getAttribute('aria-controls'));
    button.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(show));
        const icon = button.querySelector('i');
        icon.classList.toggle('fa-eye', !show);
        icon.classList.toggle('fa-eye-slash', show);
    });
});
</script>
<?php require_once '../includes/footer.php'; ?>
