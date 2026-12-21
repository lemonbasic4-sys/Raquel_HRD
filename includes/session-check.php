<?php
// ============================================
// Session Validation
// ============================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
ensureUserAccountSecuritySchema($conn);

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    // If accessing employee folder, redirect to employee login
    if (strpos($_SERVER['REQUEST_URI'], '/employee/') !== false) {
        header("Location: " . BASE_URL . "/employee/index.php");
    } else {
        header("Location: " . BASE_URL . "/index.php");
    }
    exit();
}

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Apply authorized future-dated HR Staff regularizations on the first request at/after their effective date.
applyDueStaffRegularizations($conn);

// Verify user & employee account status
if (isset($_SESSION['user_id'])) {
    $uid = (int) $_SESSION['user_id'];
    $active_chk = $conn->prepare("SELECT u.archive_session_version, u.archive_reset_required, EXISTS(SELECT 1 FROM employee_archives a WHERE a.employee_id=u.employee_id) AS archived, u.is_active AS user_active, u.account_hold, u.deleted_at AS user_deleted_at,
        e.is_active AS emp_active, e.deleted_at AS emp_deleted_at, e.employment_status
        FROM users u LEFT JOIN employees e ON u.employee_id = e.employee_id
        WHERE u.user_id = ? LIMIT 1");
    if ($active_chk) {
        $active_chk->bind_param("i", $uid);
        $active_chk->execute();
        $active_res = $active_chk->get_result();
        $row = $active_res->fetch_assoc();
        // A PHP session can outlive a database reset. Treat a missing account
        // exactly like a disabled or deleted account and force a fresh login.
        $is_emp_inactive = $row && (($row['emp_active'] !== null && (int)$row['emp_active'] === 0)
            || !empty($row['emp_deleted_at'])
            || (strcasecmp($row['employment_status'] ?? '', 'Inactive') === 0));
        if (!$row || $row['archived'] || $row['archive_reset_required'] || (int)$row['archive_session_version'] !== (int)($_SESSION['archive_session_version'] ?? 0) || !(int)$row['user_active'] || (int)($row['account_hold'] ?? 0) === 1 || !empty($row['user_deleted_at']) || $is_emp_inactive) {
            if ($row) {
                logAudit($conn, $uid, 'SESSION_REVOKED', 'Authentication', $uid,
                    'Active session ended because the account or linked employee is no longer eligible.',
                    ['module' => 'Authentication & Access']);
            }
            session_unset();
            session_destroy();
            if (strpos($_SERVER['REQUEST_URI'], '/employee/') !== false) {
                header("Location: " . BASE_URL . "/employee/index.php");
            } else {
                header("Location: " . BASE_URL . "/index.php");
            }
            exit();
        }
        $active_chk->close();
    }
}

// Personal evaluation pages are outside the CEO approval workflow.
$portalScript = $_SERVER['SCRIPT_NAME'] ?? '';
if (in_array($_SESSION['role'] ?? '', ['Employee', 'President and CEO'], true)
    && in_array(substr($portalScript, strlen(BASE_URL)), [
        '/employee/self-rating.php', '/employee/my-performance.php',
        '/employee/evaluation-history.php', '/employee/evaluation-history-view.php',
        '/employee/ajax/get-my-performance.php',
    ], true)) {
    require_once __DIR__ . '/succession-endorsements.php';
    if (successionIsCeoUser($conn, $uid)) {
        if (basename($portalScript) === 'get-my-performance.php') {
            http_response_code(403);
            header('Content-Type: application/json');
            exit(json_encode(['success' => false, 'error' => 'Access denied']));
        }
        header('Location: ' . BASE_URL . '/employee/succession-planning.php');
        exit;
    }
}

/**
 * Check if current user has the required role.
 * 
 * @param array $allowed_roles Array of allowed role strings
 */
function checkRole($allowed_roles)
{
    $current_role = $_SESSION['role'] ?? '';
    // The President/CEO also uses the employee self-service portal.
    if ($current_role === 'President and CEO'
        && in_array('Employee', $allowed_roles, true)
        && strpos($_SERVER['SCRIPT_NAME'] ?? '', BASE_URL . '/employee/') === 0) {
        return;
    }

    if (!in_array($current_role, $allowed_roles, true)) {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: 'unknown page';
        logAudit($GLOBALS['conn'], (int) ($_SESSION['user_id'] ?? 0), 'ACCESS_DENIED', 'Authentication',
            (int) ($_SESSION['user_id'] ?? 0), 'Role denied access to ' . $path . '.',
            ['module' => 'Authentication & Access', 'status' => 'Failed']);
        if (in_array('Employee', $allowed_roles, true)) {
            header("Location: " . BASE_URL . "/employee/index.php");
        } else {
            header("Location: " . BASE_URL . "/index.php");
        }
        exit();
    }
}
?>
