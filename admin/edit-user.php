<?php
$page_title = 'Reset User Password';
require_once '../includes/session-check.php';
checkRole(['Admin']);
require_once '../includes/functions.php';
ensureUserAccountSecuritySchema($conn);
$passwordRules = passwordPolicyRules($conn);

$uid = (int)($_GET['id'] ?? 0);
if ($uid <= 0) {
    redirectWith(BASE_URL . '/admin/users.php', 'danger', 'Invalid user ID.');
}

$stmt = $conn->prepare('SELECT u.archive_reset_required, u.password_hash, EXISTS(SELECT 1 FROM employee_archives a WHERE a.employee_id=u.employee_id) AS archived, u.user_id, u.username, u.full_name, u.role, u.is_active, u.account_hold, u.account_hold_reason,
    u.profile_picture AS user_profile_picture, e.profile_picture AS employee_profile_picture, e.job_title
    FROM users u LEFT JOIN employees e ON u.employee_id = e.employee_id WHERE u.user_id = ? LIMIT 1');
$stmt->bind_param('i', $uid);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$user) {
    redirectWith(BASE_URL . '/admin/users.php', 'danger', 'User not found.');
}
$can_edit_username = in_array($user['role'], ['HR Manager', 'HR Supervisor', 'HR Staff'], true);
$page_title = 'Manage Account Credentials';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $password = (string)($_POST['password'] ?? '');
    $confirmation = (string)($_POST['confirm_password'] ?? '');
    $release_hold = !empty($user['account_hold']) && isset($_POST['release_hold']);
    if ($user['archived'] || ($user['archive_reset_required'] && ($password === '' || password_verify($password, $user['password_hash'])))) {
        redirectWith(BASE_URL . '/admin/edit-user.php?id=' . $uid, 'warning', $user['archived'] ? 'Restore the employee before updating credentials.' : 'Enter a new password to restore portal access.');
    }
    $new_username = $can_edit_username ? trim((string)($_POST['username'] ?? '')) : $user['username'];
    $username_changed = $new_username !== $user['username'];
    if ($can_edit_username && !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $new_username)) {
        redirectWith(BASE_URL . "/admin/edit-user.php?id=$uid", 'danger', 'Username must be 3â€“50 characters and use only letters, numbers, dots, underscores, or hyphens.');
    }
    if ($password === '' && !$release_hold && !$username_changed) {
        redirectWith(BASE_URL . "/admin/edit-user.php?id=$uid", 'danger', 'Change the username, enter a new password, or select Release hold.');
    }
    if ($password !== '' && ($policyError = passwordPolicyError($password, $passwordRules)) !== '') {
        redirectWith(BASE_URL . "/admin/edit-user.php?id=$uid", 'danger', $policyError);
    }
    if ($password !== $confirmation) {
        redirectWith(BASE_URL . "/admin/edit-user.php?id=$uid", 'danger', 'New passwords do not match. Try again.');
    }
    if ($username_changed) {
        $check = $conn->prepare('SELECT user_id FROM users WHERE username = ? AND user_id != ? LIMIT 1');
        $check->bind_param('si', $new_username, $uid);
        $check->execute();
        $username_taken = $check->get_result()->num_rows > 0;
        $check->close();
        if ($username_taken) {
            redirectWith(BASE_URL . "/admin/edit-user.php?id=$uid", 'danger', 'Username is already in use.');
        }
    }

    $conn->begin_transaction();
    try {
        if ($username_changed) {
            $update = $conn->prepare('UPDATE users SET username = ? WHERE user_id = ?');
            $update->bind_param('si', $new_username, $uid);
            if (!$update->execute()) {
                throw new RuntimeException('Username update failed.');
            }
            $update->close();
        }
        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $update = $conn->prepare('UPDATE users SET password_hash = ?, archive_reset_required=0 WHERE user_id = ? AND NOT EXISTS(SELECT 1 FROM employee_archives a WHERE a.employee_id=users.employee_id)');
            $update->bind_param('si', $hash, $uid);
            if (!$update->execute()) {
                throw new RuntimeException('Password update failed.');
            }
            $update->close();
        }

        if ($release_hold) {
            $release = $conn->prepare('UPDATE users SET account_hold = 0, account_hold_reason = NULL,
                account_hold_at = NULL, account_hold_movement_id = NULL WHERE user_id = ?');
            $release->bind_param('i', $uid);
            if (!$release->execute()) {
                throw new RuntimeException('Account hold release failed.');
            }
            $release->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Admin account access update failed: ' . $e->getMessage());
        redirectWith(BASE_URL . "/admin/edit-user.php?id=$uid", 'danger', 'Could not update account access.');
    }

    if ($password !== '') {
        logAudit($conn, (int)$_SESSION['user_id'], 'CHANGE_PASSWORD', 'User', $uid, 'Administrator reset an account password.');
    }
    if ($username_changed) {
        logAudit($conn, (int)$_SESSION['user_id'], 'UPDATE', 'User', $uid, 'Administrator changed an HR portal username.',
            ['previous_value' => 'Username: ' . $user['username'], 'new_value' => 'Username: ' . $new_username]);
    }
    if ($release_hold) {
        logAudit($conn, (int)$_SESSION['user_id'], 'ACCOUNT_HOLD_RELEASED', 'User', $uid,
            $password === '' ? 'Administrator released an account hold; password unchanged.' : 'Administrator released an account hold after resetting the password.');
    }
    $updates = [];
    if ($username_changed) $updates[] = 'Username updated';
    if ($password !== '') $updates[] = 'password updated';
    if ($release_hold) $updates[] = 'account hold released';
    $result_message = ucfirst(implode(', ', $updates)) . '.';
    notifyOtherAdmins($conn, (int)$_SESSION['user_id'], 'User Account Access Updated',
        'An administrator updated access for ' . $new_username . '. ' . $result_message,
        BASE_URL . '/admin/edit-user.php?id=' . $uid, 'accounts');
    if ($password !== '') {
        $_SESSION['new_employee_credentials'] = [
            'username' => $new_username,
            'full_name' => $user['full_name'],
            'password' => $password,
            'password_reset_message' => $result_message,
        ];
    }
    redirectWith(BASE_URL . '/admin/users.php', 'success', $result_message);
}

require_once '../includes/header.php';
?>
<style>
.admin-edit-user-page { max-width:1100px; margin:0 auto; }
.admin-edit-user-page .account-hero { padding:1rem 1.25rem; margin-bottom:1rem; border-radius:14px; background:linear-gradient(120deg,#183b09,#315806); color:#fff; }
.admin-edit-user-page .account-hero-top { display:flex; justify-content:space-between; align-items:center; gap:1rem; margin-bottom:.75rem; }
.admin-edit-user-page .account-back { color:rgba(255,255,255,.9); font-size:.78rem; font-weight:700; text-decoration:none; }
.admin-edit-user-page .account-status { padding:.35rem .65rem; border-radius:999px; background:rgba(255,255,255,.13); font-size:.72rem; font-weight:700; }
.admin-edit-user-page .account-person { display:flex; align-items:center; gap:1rem; }
.admin-edit-user-page .account-avatar { width:54px; height:54px; object-fit:cover; border-radius:50%; border:3px solid rgba(255,255,255,.5); }
.admin-edit-user-page .account-eyebrow { color:#f3cf62; font-size:.68rem; font-weight:750; letter-spacing:.09em; text-transform:uppercase; }
.admin-edit-user-page .account-name { margin:.15rem 0; font-size:1.18rem; font-weight:800; }
.admin-edit-user-page .account-role { margin:0; color:rgba(255,255,255,.75); font-size:.85rem; }
.admin-edit-user-page > .d-flex, .admin-edit-user-page .card-header, .admin-edit-user-page .card-body > .d-flex { display:none !important; }
.admin-edit-user-page .content-card { padding:1rem 1.2rem 1.1rem; border:1px solid #e2eae0; border-radius:14px; background:#fff; box-shadow:0 7px 22px rgba(29,63,31,.06); }
.admin-edit-user-page .card-body { padding:0; }
.admin-edit-user-page .content-card h2 { margin:0 0 .2rem; font-size:1.05rem; font-weight:800; }
.admin-edit-user-page .account-subtitle { margin-bottom:1rem; color:#68766d; font-size:.78rem; }
.admin-edit-user-page .account-fields { max-width:760px; }
.admin-edit-user-page .account-field { margin-bottom:.85rem; }
.admin-edit-user-page .account-field label { display:block; margin-bottom:.3rem; font-size:.75rem; font-weight:800; }
.admin-edit-user-page .account-field .form-control { min-height:39px; border-radius:7px; font-size:.86rem; }
.admin-edit-user-page .credential-password { position:relative; }
.admin-edit-user-page .credential-password input { width:100%; padding-right:3rem; }
.admin-edit-user-page .credential-password input::-ms-reveal { display:none; }
.admin-edit-user-page .credential-eye {
    position:absolute; top:50%; right:1px; transform:translateY(-50%); width:2.75rem; height:100%; min-height:0;
    display:grid; place-items:center; padding:0; border:0; border-radius:6px;
    color:#506253; background:transparent; cursor:pointer;
}
.admin-edit-user-page .credential-eye:hover { background:#edf4ed; }
.admin-edit-user-page .credential-eye:focus-visible { outline:2px solid #366735; outline-offset:-3px; }
.admin-edit-user-page .account-field .form-text { margin-top:.25rem; font-size:.7rem; }
.admin-edit-user-page .account-info-row { margin-top:1rem; padding:.75rem .9rem; border-radius:9px; background:#f2f8f1; font-size:.82rem; }
.admin-edit-user-page .account-actions { display:flex; justify-content:flex-end; gap:.6rem; margin-top:1rem; padding-top:.9rem; border-top:1px solid #e8eee6; }
.admin-edit-user-page .account-actions .btn { padding:.5rem 1.2rem; border-radius:9px; font-size:.85rem; font-weight:700; }
@media (max-width:575.98px) { .admin-edit-user-page .account-hero-top { align-items:flex-start; } .admin-edit-user-page .account-card { padding:.9rem; } }
</style>
<div class="admin-edit-user-page">
    <div class="account-hero">
        <div class="account-hero-top">
            <a href="<?php echo BASE_URL; ?>/admin/users.php" class="account-back"><i class="fas fa-arrow-left me-2"></i>Back to Users</a>
            <span class="account-status"><i class="fas fa-<?php echo !empty($user['account_hold']) ? 'lock' : (!empty($user['is_active']) ? 'check-circle' : 'ban'); ?> me-1"></i><?php echo !empty($user['account_hold']) ? 'Account on hold' : (!empty($user['is_active']) ? 'Account active' : 'Account inactive'); ?></span>
        </div>
        <div class="account-person">
            <img src="<?php echo getUserAvatar($user['user_profile_picture'], $user['employee_profile_picture']); ?>" alt="Profile" class="account-avatar">
            <div>
                <div class="account-eyebrow"><?php echo $can_edit_username ? 'HR Portal Account' : 'System Account'; ?></div>
                <h1 class="account-name"><?php echo e($user['full_name']); ?></h1>
                <p class="account-role"><?php echo e($user['job_title'] ?: $user['role']); ?></p>
            </div>
        </div>
    </div>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <p class="text-muted mb-0">Update account credentials or release an account hold</p>
        <a href="<?php echo BASE_URL; ?>/admin/users.php" class="btn btn-secondary"><i class="fas fa-arrow-left me-2"></i>Back to Users</a>
    </div>
    <div class="content-card">
        <div class="card-header"><h5 class="mb-0"><i class="fas fa-key me-2"></i>Manage Account Credentials: <?php echo e($user['full_name']); ?></h5></div>
        <div class="card-body">
            <h2>Portal Credentials</h2>
            <p class="account-subtitle">Update the username or password for this account.</p>
            <div class="d-flex align-items-center gap-3 mb-4">
                <img src="<?php echo getUserAvatar($user['user_profile_picture'], $user['employee_profile_picture']); ?>"
                    alt="Profile" class="rounded-circle" style="width:64px;height:64px;object-fit:cover;">
                <div><strong><?php echo e($user['username']); ?></strong><div class="text-muted small"><?php echo e($user['role']); ?><?php if (!empty($user['job_title'])): ?> Â· <?php echo e($user['job_title']); ?><?php endif; ?></div></div>
            </div>
            <?php if ($user['archive_reset_required'] || $user['archived']): ?>
        <div class="alert alert-warning"><?= $user['archived'] ? 'Archived employee. Restore the profile before resetting credentials.' : 'Portal access is blocked until an administrator assigns a new password.' ?></div>
        <?php endif; ?>
        <form method="post">
                <?php echo csrfField(); ?>
                <div class="account-fields">
                <?php if ($can_edit_username): ?>
                    <div class="account-field">
                        <label class="form-label" for="editUsername">Portal Username</label>
                        <input type="text" class="form-control" name="username" id="editUsername" value="<?php echo e($user['username']); ?>" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" autocomplete="off" required>
                        <div class="form-text">The username used to log in to the HR portal.</div>
                    </div>
                <?php else: ?>
                    <div class="account-field">
                        <label class="form-label" for="currentUsername">Username</label>
                        <input type="text" class="form-control" id="currentUsername" value="<?php echo e($user['username']); ?>" disabled>
                    </div>
                <?php endif; ?>
                <div class="account-field">
                    <label class="form-label" for="newPassword">New Password</label>
                    <div class="credential-password">
                        <input type="password" class="form-control" name="password" id="newPassword" autocomplete="new-password">
                        <button type="button" class="credential-eye" aria-label="Show new password" aria-controls="newPassword" aria-pressed="false">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="credentialStrength" class="mt-2" hidden>
                        <div class="progress" style="height:4px"><div class="progress-bar"></div></div>
                        <small aria-live="polite"></small>
                    </div>
                    <div class="form-text" id="credentialHint">Use <?= e(implode(', ', array_keys($passwordRules))) ?>. Leave blank to keep the current password.</div>
                </div>
                <div class="account-field">
                    <label class="form-label" for="confirmPassword">Confirm Password</label>
                    <div class="credential-password">
                        <input type="password" class="form-control" name="confirm_password" id="confirmPassword" autocomplete="new-password">
                        <button type="button" class="credential-eye" aria-label="Show password confirmation" aria-controls="confirmPassword" aria-pressed="false">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="form-text" id="passwordFeedback" aria-live="polite"></div>
                </div>
                </div>
                <?php if (!empty($user['account_hold'])): ?>
                    <div class="account-info-row">
                        <strong><i class="fas fa-lock me-1"></i>Account on hold</strong>
                        <div class="small mt-1"><?php echo e($user['account_hold_reason'] ?: 'This account requires Admin review before access can resume.'); ?></div>
                        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="release_hold" id="releaseHold"><label class="form-check-label" for="releaseHold">Release hold</label></div>
                    </div>
                <?php else: ?>
                    <div class="account-info-row"><strong>Account Status</strong><div class="text-muted small"><?php echo !empty($user['is_active']) ? 'Active' : 'Inactive'; ?>. Manage status from User Management.</div></div>
                <?php endif; ?>
                <div class="account-actions">
                    <a href="<?php echo BASE_URL; ?>/admin/users.php" class="btn btn-light">Cancel</a>
                    <button type="submit" class="btn btn-success">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
const passwordInput = document.getElementById('newPassword');
const confirmationInput = document.getElementById('confirmPassword');
const passwordRules = Object.entries(<?= json_encode($passwordRules) ?>);
const strengthMeter = document.getElementById('credentialStrength');
const credentialHint = document.getElementById('credentialHint');
const initialHint = credentialHint.textContent;
function updateCredentialFeedback() {
    const value = passwordInput.value;
    const missing = passwordRules.filter(([, pattern]) => !new RegExp(pattern, 'su').test(value));
    const error = value && missing.length ? 'Still needed: ' + missing.map(([label]) => label).join(' · ') : '';
    const fraction = 1 - missing.length / passwordRules.length;
    const level = !missing.length ? 'Strong' : fraction >= 0.5 ? 'Fair' : 'Weak';
    strengthMeter.hidden = !value;
    const bar = strengthMeter.querySelector('.progress-bar');
    bar.style.width = Math.max(10, fraction * 100) + '%';
    bar.className = 'progress-bar ' + ({Weak:'bg-danger', Fair:'bg-warning', Strong:'bg-success'})[level];
    strengthMeter.querySelector('small').textContent = value ? level : '';
    credentialHint.textContent = value ? error : initialHint;
    const mismatch = confirmationInput.value !== value;
    passwordInput.setCustomValidity(error);
    confirmationInput.setCustomValidity(mismatch ? 'Passwords must match.' : '');
    const feedback = document.getElementById('passwordFeedback');
    feedback.textContent = confirmationInput.value ? (mismatch ? 'Passwords do not match.' : 'Passwords match.') : '';
    feedback.className = 'form-text ' + (mismatch ? 'text-danger' : 'text-success');
}
[passwordInput, confirmationInput].forEach(input => input.addEventListener('input', updateCredentialFeedback));
document.querySelectorAll('.credential-eye').forEach(button => {
    const input = document.getElementById(button.getAttribute('aria-controls'));
    button.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(show));
        button.querySelector('i').className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
    });
});
</script>
<?php require_once '../includes/footer.php'; ?>
