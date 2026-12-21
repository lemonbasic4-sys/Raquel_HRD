<?php
if (!isset($conn)) { http_response_code(404); exit; }
checkRole(['Admin','Regular Admin']);
$resetScope = "u.archive_reset_required=1 AND u.deleted_at IS NULL AND e.deleted_at IS NULL
    AND u.role IN ('HR Manager','HR Supervisor','HR Staff','Employee','President and CEO')
    AND NOT EXISTS (SELECT 1 FROM employee_archives a WHERE a.employee_id=e.employee_id)";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['archive_reset_user'])) {
    verifyCsrfToken();
    $uid = (int)$_POST['archive_reset_user'];
    $password = (string)($_POST['new_password'] ?? '');
    $error = passwordPolicyError($password,passwordPolicyRules($conn));
    if ($error || $password === '' || $password !== ($_POST['confirm_password'] ?? null)) {
        redirectWith('employee-accounts.php','warning',$error ?: 'Enter and confirm a new password.');
    }
    ensureAuditTrailSchema($conn);
    $conn->begin_transaction();
    try {
        $target = $conn->query("SELECT u.password_hash FROM users u JOIN employees e ON e.employee_id=u.employee_id
            WHERE u.user_id=$uid AND $resetScope FOR UPDATE")->fetch_assoc();
        if (!$target || password_verify($password,$target['password_hash'])) {
            throw new DomainException('Select a restored account and assign a different password.');
        }
        $hash = password_hash($password,PASSWORD_DEFAULT);
        $stmt = $conn->prepare('UPDATE users SET archive_reset_required=0,password_hash=?,must_change_password=1 WHERE user_id=?');
        $stmt->bind_param('si',$hash,$uid);
        $stmt->execute();
        logAudit($conn,(int)$_SESSION['user_id'],'CHANGE_PASSWORD','User',$uid,'Administrator issued a new password after employee restoration.');
        $conn->commit();
        redirectWith('employee-accounts.php','success','New password assigned. Existing employment and account restrictions still apply.');
    } catch (Throwable $error) {
        $conn->rollback();
        redirectWith('employee-accounts.php','warning',$error instanceof DomainException ? $error->getMessage() : 'Password update failed.');
    }
}
$archiveResetAccounts = $conn->query("SELECT u.user_id,u.username,u.role,e.employee_code,e.first_name,e.last_name
    FROM users u JOIN employees e ON e.employee_id=u.employee_id WHERE $resetScope ORDER BY e.last_name,e.first_name,u.role");
