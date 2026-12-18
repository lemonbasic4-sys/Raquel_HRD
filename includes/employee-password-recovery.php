<?php
function ensureEmployeeRecoverySchema($conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS employee_password_requests (
        request_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL, employee_id INT NOT NULL,
        proposed_hash VARCHAR(255) NULL, previous_digest CHAR(64) NOT NULL,
        reference_digest CHAR(64) NOT NULL,
        status ENUM('Pending','Approved','Declined','Closed') NOT NULL DEFAULT 'Pending',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL, reviewed_by INT NULL,
        INDEX(user_id,status,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function submitEmployeeRecovery($conn, string $identifier, string $password, string $reference, string $portal = 'employee'): bool
{
    $roleFilter = $portal === 'hris' ? "u.role <> 'Employee'" : "u.employee_id IS NOT NULL AND u.role IN ('Employee','President and CEO')";
    $matches = annualQuery($conn, "SELECT u.user_id,COALESCE(u.employee_id,0) AS employee_id,u.password_hash FROM users u
        LEFT JOIN employees e ON e.employee_id=u.employee_id
        WHERE (BINARY u.username=? OR e.employee_code=?) AND ($roleFilter)
        AND u.deleted_at IS NULL AND e.deleted_at IS NULL LIMIT 2 FOR UPDATE", [$identifier,$identifier]);
    if (count($matches) !== 1) return false;
    $account = $matches[0];
    $pending = annualQuery($conn, "SELECT request_id FROM employee_password_requests
        WHERE user_id=? AND status='Pending' LIMIT 1 FOR UPDATE", [$account['user_id']]);
    if ($pending) throw new DomainException('You already have a pending password reset request. Check its status using your original ticket reference.');
    $recent = annualQuery($conn, "SELECT COUNT(*) AS total FROM employee_password_requests
        WHERE user_id=? AND created_at > NOW()-INTERVAL 1 HOUR", [$account['user_id']]);
    if ($recent[0]['total'] >= 5) throw new DomainException('Too many requests. Please try again later.');
    $admins = annualQuery($conn, "SELECT user_id FROM users WHERE (role='Admin' OR (role='Regular Admin' AND ? > 0)) AND is_active=1
        AND deleted_at IS NULL AND COALESCE(account_hold,0)=0 AND user_id<>?", [$account['employee_id'], $account['user_id']]);
    if (!$admins) throw new RuntimeException('No available recovery reviewer');
    $stmt = $conn->prepare('INSERT INTO employee_password_requests
        (user_id,employee_id,proposed_hash,previous_digest,reference_digest) VALUES (?,?,?,?,?)');
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $previous = hash('sha256', $account['password_hash']);
    $digest = hash('sha256', $reference);
    $stmt->bind_param('iisss', $account['user_id'], $account['employee_id'], $hash, $previous, $digest);
    $stmt->execute();
    $link = BASE_URL . '/admin/password-request.php?id=' . $stmt->insert_id;
    foreach ($admins as $admin) {
        createNotification($conn, $admin['user_id'], 'Password reset verification requested',
            'Review the employee profile and verify the request with the employee.', $link);
    }
    return true;
}

function reviewEmployeeRecovery($conn, int $id, int $admin, string $action, string $reference): void
{
    $request = annualQuery($conn, "SELECT r.*,u.password_hash FROM employee_password_requests r
        JOIN users u ON u.user_id=r.user_id AND COALESCE(u.employee_id,0)=r.employee_id
        LEFT JOIN employees e ON e.employee_id=u.employee_id
        WHERE r.request_id=? AND r.status='Pending' AND u.user_id<>?
        AND u.deleted_at IS NULL AND e.deleted_at IS NULL FOR UPDATE", [$id,$admin])[0] ?? null;
    if ($request && ($_SESSION['role'] ?? '') === 'Regular Admin' && !(int)$request['employee_id']) throw new DomainException('Standalone accounts require Superadmin review.');
    if (!$request) throw new DomainException('This request is no longer available.');
    $status = 'Declined';
    if ($action === 'approve') {
        if (!hash_equals($request['reference_digest'], hash('sha256', strtoupper(trim($reference))))) {
            throw new DomainException('The reference does not match this request.');
        }
        if (!hash_equals($request['previous_digest'], hash('sha256', $request['password_hash']))) {
            throw new DomainException('Credentials have changed since submission. Decline this request and ask for a new one.');
        }
        $stmt = $conn->prepare('UPDATE users SET password_hash=? WHERE user_id=?');
        $stmt->bind_param('si', $request['proposed_hash'], $request['user_id']);
        $stmt->execute();
        $status = 'Approved';
        $stmt = $conn->prepare("UPDATE employee_password_requests SET status='Closed',proposed_hash=NULL,reviewed_at=NOW(),reviewed_by=?
            WHERE user_id=? AND request_id<>? AND status='Pending'");
        $stmt->bind_param('iii', $admin, $request['user_id'], $id);
        $stmt->execute();
    } elseif ($action !== 'decline') {
        throw new DomainException('Invalid review action.');
    }
    $stmt = $conn->prepare('UPDATE employee_password_requests SET status=?,proposed_hash=NULL,reviewed_at=NOW(),reviewed_by=? WHERE request_id=?');
    $stmt->bind_param('sii', $status, $admin, $id);
    $stmt->execute();
    logAudit($conn, $admin, 'UPDATE', 'employee_password_requests', $id, "Employee password reset request $status.");
}
