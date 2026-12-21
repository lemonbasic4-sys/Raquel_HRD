<?php
require_once __DIR__ . '/includes/session-check.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/staff-employee-access.php';
require_once __DIR__ . '/includes/employee-permanent-deletion.php';
require_once __DIR__ . '/includes/employee-archive.php';
checkRole(['HR Manager', 'HR Supervisor', 'HR Staff']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
verifyCsrfToken();
$role = $_SESSION['role'];
$actor = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';
$directory = ['HR Manager'=>'manager','HR Supervisor'=>'supervisor','HR Staff'=>'staff'][$role];
$review = in_array($action, ['approve','reject'], true);
$page = $review ? ($role === 'HR Manager' ? 'pending-approvals.php?tab=deletions' : 'pending-endorsements.php?tab=deletions')
                : (empty($_POST['archive_view']) ? 'employees.php' : 'archived-employees.php');
$return = BASE_URL . "/$directory/$page";
if (!in_array($action, ['preview','archive','restore','request','approve','reject'], true)
    || ($role === 'HR Staff' && (!in_array($action,['preview','archive','restore'],true) || !staffCanManageEmployees($conn, $actor)))) {
    http_response_code(403);
    exit;
}
$eid = (int) ($_POST['employee_id'] ?? 0);
try {
    if ($action === 'preview' || $action === 'archive') {
        ensureEmployeeChangeRequests($conn);
        ensureStaffEmployeeAccessSchema($conn);
    }
    ensureAuditTrailSchema($conn);
    $conn->begin_transaction();
    if ($review) {
        $rid = (int) ($_POST['request_id'] ?? 0);
        $request = $conn->query("SELECT * FROM employee_deletion_requests WHERE request_id=$rid FOR UPDATE")->fetch_assoc();
        if (!$request || $request['status'] !== 'Pending' || $request['reviewer_role'] !== $role || (int)$request['requested_by'] === $actor) {
            throw new DomainException('This request is unavailable for review.');
        }
        $eid = (int)$request['employee_id'];
    }
    $employee = $conn->query("SELECT employee_code,first_name,last_name FROM employees WHERE employee_id=$eid
        AND NOT EXISTS (SELECT 1 FROM users WHERE employee_id=$eid AND role IN ('Admin','Regular Admin')) FOR UPDATE")->fetch_assoc();
    if (!$employee) {
        throw new DomainException('Employee is unavailable.');
    }
    $name = trim($employee['first_name'].' '.$employee['last_name']);
    $identity = "$name (" . $employee['employee_code'] . ")";
    if (in_array($action, ['preview','archive','restore'], true)) {
        $archived = employeeArchiveDetails($conn,$eid);
        $accounts = $conn->query("SELECT role,is_active,account_hold,archive_reset_required FROM users WHERE employee_id=$eid AND deleted_at IS NULL ORDER BY role,user_id")->fetch_all(MYSQLI_ASSOC);
        $portals = [];
        foreach ($accounts as $account) {
            $portal = in_array($account['role'], ['Employee','President and CEO'],true) ? 'Employee Portal' : 'HR Portal';
            $active = !$archived && !$account['archive_reset_required'] && $account['is_active'] && !$account['account_hold'];
            $portals[] = "$portal (" . $account['role'] . ') - ' . ($active ? 'Enabled' : 'Blocked');
        }
        $work = $archived ? [] : employeeArchivePendingWork($conn,$eid,array_column($accounts,'role'));
        $reviewToken = hash('sha256',json_encode([$eid,$work,$portals,$archived]));
        if ($action === 'preview') {
            $conn->commit();
            header('Content-Type: application/json');
            echo json_encode(['identity'=>$identity,'archived'=>(bool)$archived,'work'=>$work,'accounts'=>$portals,'token'=>$reviewToken]);
            exit;
        }
        if (!hash_equals($reviewToken,(string)($_POST['review_token'] ?? ''))) {
            throw new DomainException('Employee details changed. Open the confirmation again.');
        }
        if ($action === 'archive') {
            $actorEmployeeId = (int) ($_SESSION['employee_id'] ?? 0);
            if ($actorEmployeeId > 0 && $actorEmployeeId === $eid) {
                throw new DomainException('You cannot archive your own employee record.');
            }
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($archived || $reason === '' || mb_strlen($reason)>500) throw new DomainException('Enter an archive reason of up to 500 characters for an unarchived employee.');
            $stmt=$conn->prepare('INSERT INTO employee_archives(employee_id,archived_by,reason) VALUES(?,?,?)');
            $stmt->bind_param('iis',$eid,$actor,$reason);
            $stmt->execute();
            $message = "Archived $identity. Reason: $reason";
            $notice = ($_SESSION['full_name'] ?? 'HR') . " archived $identity on " . date('M j, Y g:i A') . ". Reason: $reason. Linked accounts blocked: " . (implode(', ',array_unique(array_map(static fn($a)=>$a['role'],$accounts))) ?: 'None') . '.';
            foreach ($conn->query("SELECT user_id FROM users WHERE role='Regular Admin' AND is_active=1 AND deleted_at IS NULL") as $admin) {
                createNotification($conn,(int)$admin['user_id'],'Employee Archived',$notice,BASE_URL.'/admin/employee-accounts.php','portal',0);
            }
        } else {
            if (!$archived) throw new DomainException('Employee is already restored.');
            $conn->query("DELETE FROM employee_archives WHERE employee_id=$eid");
            $message = "Restored $identity. Linked accounts require an administrator password reset.";
        }
        $conn->query("UPDATE users SET archive_reset_required=1, archive_session_version=archive_session_version+1 WHERE employee_id=$eid");
    } elseif ($action === 'request') {
        $actorEmployeeId = (int) ($_SESSION['employee_id'] ?? 0);
        if ($actorEmployeeId > 0 && $actorEmployeeId === $eid) {
            throw new DomainException('You cannot request deletion of your own employee record.');
        }

        $reviewer = $role === 'HR Manager' ? 'HR Supervisor' : 'HR Manager';
        $recipients = $conn->prepare("SELECT u.user_id FROM users u LEFT JOIN employees e ON e.employee_id=u.employee_id
            WHERE u.role=? AND u.user_id<>? AND u.is_active=1 AND u.deleted_at IS NULL AND u.account_hold=0
            AND u.archive_reset_required=0 AND (e.employee_id IS NULL OR (e.is_active=1 AND e.deleted_at IS NULL))
            AND NOT EXISTS (SELECT 1 FROM employee_archives a WHERE a.employee_id=u.employee_id)");
        $recipients->bind_param('si', $reviewer, $actor);
        $recipients->execute();
        $recipientRows = $recipients->get_result()->fetch_all(MYSQLI_ASSOC);
        $recipients->close();

        if (empty($recipientRows)) {
            throw new DomainException("Cannot submit deletion request: no active $reviewer account is available to review and approve this request.");
        }

        $name = trim($employee['first_name'].' '.$employee['last_name']);
        $stmt = $conn->prepare('INSERT INTO employee_deletion_requests (employee_id,employee_name,requested_by,reviewer_role) VALUES (?,?,?,?)');
        $stmt->bind_param('isis', $eid, $name, $actor, $reviewer);
        $stmt->execute();
        $requestId = $stmt->insert_id;
        $reviewPage = $reviewer === 'HR Manager' ? '/manager/pending-approvals.php' : '/supervisor/pending-endorsements.php';
        $link = BASE_URL . $reviewPage . '?tab=deletions&request_id=' . $requestId;
        foreach ($recipientRows as $recipient) {
            createNotification($conn, (int) $recipient['user_id'], 'Employee deletion requested',
                "Review the pending deletion request for $identity.", $link, 'approvals', 1);
        }
        $message = "Deletion request submitted for $reviewer approval.";
    } else {
        if ($action === 'approve') {
            deleteApprovedEmployee($conn, $eid);
        }
        $status = $action === 'approve' ? 'Approved' : 'Rejected';
        $conn->query("UPDATE employee_deletion_requests SET status='$status', reviewed_by=$actor, reviewed_at=NOW() WHERE request_id=$rid");
        $message = $action === 'approve' ? 'Deletion approved. Employee deleted permanently.' : 'Deletion request rejected.';
    }
    logAudit($conn, $actor, 'UPDATE', 'Employee', $eid, $message);
    $conn->commit();
    redirectWith($return, 'success', $message);
} catch (Throwable $error) {
    $conn->rollback();
    error_log('Employee record action: '.$error->getMessage());
    $message = $error instanceof DomainException ? $error->getMessage() : 'Action could not be completed. Employee records were preserved.';
    if ($error->getCode() === 1062) {
        $message = $action === 'archive' ? 'Employee is already archived.' : 'A deletion request is already pending.';
    }
    redirectWith($return, 'warning', $message);
}
