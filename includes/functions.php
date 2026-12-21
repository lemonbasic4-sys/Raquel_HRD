<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/annual-evaluations.php';
require_once __DIR__ . '/quarterly-evaluations.php';
require_once __DIR__ . '/hr-supervisor-succession.php';

// ============================================

// Helper Functions

// ============================================



// ============================================
// CSRF Protection
// ============================================

/**
 * Generate (or retrieve) the session-scoped CSRF token.
 * Call this on any page that renders a POST form.
 */
function generateCsrfToken(): string
{
    startAppSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render a hidden CSRF input field for use inside HTML forms.
 */
function csrfField(): string
{
    $token = generateCsrfToken();
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Verify the CSRF token submitted with a POST request.
 * Accepts token from POST body (forms) or X-CSRF-Token header (AJAX/fetch).
 * Immediately terminates the request with 403 if invalid.
 */
function verifyCsrfToken(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $submitted = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

    if (empty($submitted) && function_exists('getallheaders')) {
        $headers = array_change_key_case(getallheaders(), CASE_LOWER);
        $submitted = $headers['x-csrf-token'] ?? '';
    }

    $expected = $_SESSION['csrf_token'] ?? '';

    if (empty($expected) || !hash_equals($expected, $submitted)) {
        http_response_code(403);
        $is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
                   || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
                   || str_contains($_SERVER['HTTP_CONTENT_TYPE'] ?? ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')
                   || str_contains($_SERVER['REQUEST_URI'] ?? '', '/ajax/')
                   || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/ajax/');
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Invalid CSRF token. Please refresh the page and try again.',
            ]);
        } else {
            $fav_logo = BASE_URL . '/assets/img/logo/logo.png';
            echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Security Error</title>'
               . '<link rel="icon" type="image/png" href="' . $fav_logo . '">'
               . '<style>body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f8f9fa;}'
               . '.card{background:#fff;border-radius:12px;padding:2.5rem;max-width:420px;text-align:center;box-shadow:0 4px 24px rgba(0,0,0,.1);}'
               . '.icon{font-size:3rem;margin-bottom:1rem;}.btn{display:inline-block;margin-top:1.5rem;padding:.75rem 2rem;background:#d32f2f;color:#fff;'
               . 'border-radius:8px;text-decoration:none;font-weight:600;}</style></head>'
               . '<body><div class="card"><div class="icon">&#x26a0;&#xfe0f;</div>'
               . '<h2 style="color:#d32f2f;margin:0 0 .5rem">Security Error</h2>'
               . '<p style="color:#555;margin:0">Invalid or missing CSRF token.<br>Please go back and try again.</p>'
               . '<a class="btn" href="javascript:history.back()">&#8592; Go Back</a></div></body></html>';
        }
        exit;
    }
}



/**

 * Sanitize output to prevent XSS

 */

function e($string)
{
    if ($string === null || $string === '') {
        return '';
    }
    if (!mb_check_encoding($string, 'UTF-8')) {
        $string = mb_convert_encoding($string, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
    }
    return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}



/**

 * Get a time-based greeting for the logged-in user

 * Returns HTML string with greeting text and icon

 */

function getGreeting($full_name = '')
{

    // Use Philippine Standard Time (UTC+8) explicitly to avoid server UTC offset issues

    $now = new DateTime('now', new DateTimeZone('Asia/Manila'));

    $hour = (int) $now->format('G'); // 0-23



    if ($hour >= 5 && $hour < 12) {

        $greeting = 'Good morning';

        $icon = 'fas fa-sun';

        $color = '#F6C23E';

    } elseif ($hour >= 12 && $hour < 18) {

        $greeting = 'Good afternoon';

        $icon = 'fas fa-cloud-sun';

        $color = '#F6A623';

    } else {

        $greeting = 'Good evening';

        $icon = 'fas fa-moon';

        $color = '#a78bfa';

    }



    // Extract first name only for a friendly feel

    $first_name = trim(explode(' ', trim($full_name))[0]);

    $display = $first_name ? ", {$first_name}!" : '!';



    return '<span style="opacity:.85;font-size:.92rem;font-weight:500;">'

        . '<i class="' . $icon . ' me-2" style="color:' . $color . ';"></i>'

        . $greeting . e($display)

        . '</span>';

}



/**

 * Get employee profile picture URL with fallback

 */

function getEmployeeAvatar($profile_picture)
{

    $fallback = BASE_URL . '/assets/img/logo/logo.png';

    if (!empty($profile_picture)) {

        // Check standard employee folder

        $path = __DIR__ . '/../assets/img/employees/' . $profile_picture;

        if (file_exists($path)) {

            return BASE_URL . '/assets/img/employees/' . $profile_picture;

        }

        // Check sample images folder (for seed data support)

        $path_sample = __DIR__ . '/../assets/img/sample_images/' . $profile_picture;

        if (file_exists($path_sample)) {

            return BASE_URL . '/assets/img/sample_images/' . $profile_picture;

        }

    }

    return $fallback;

}

/**
 * Get a system account avatar, falling back to the linked employee avatar.
 */
function getUserAvatar($user_profile_picture, $employee_profile_picture = null)
{
    if (!empty($user_profile_picture)) {
        $path = __DIR__ . '/../assets/img/users/' . $user_profile_picture;
        if (file_exists($path)) {
            return BASE_URL . '/assets/img/users/' . $user_profile_picture;
        }
    }

    return getEmployeeAvatar($employee_profile_picture);
}



/**

 * Get the company-facing employee ID/code for display.

 */

function getEmployeeDisplayId($employee)
{

    if (is_array($employee) && !empty($employee['employee_code'])) {

        return (string) $employee['employee_code'];

    }



    if (is_array($employee) && !empty($employee['employee_id'])) {

        return (string) $employee['employee_id'];

    }



    return 'Not Assigned';

}



/**

 * Create a notification for a user

 */

function createNotification($conn, $user_id, $title, $message, $link = null, $category = null, $needs_action = null)
{
    if ($needs_action && in_array($title, ['Quarterly self-rating submitted', 'Quarterly 360 rating available'], true)
        && is_string($link) && str_contains($link, '/employee/performance-evaluation.php')) {
        $title = 'Quarterly review tasks';
        $message = 'Employees submitted Quarterly self-ratings. Open Performance Evaluation to review pending KRA and 360 rating tasks.';
        $link = explode('?', $link, 2)[0] . '?category=quarterly&view=peers';
        $existing = $conn->prepare("SELECT notification_id FROM notifications
            WHERE user_id = ? AND title IN ('Quarterly review tasks', 'Quarterly self-rating submitted', 'Quarterly 360 rating available')
            ORDER BY notification_id DESC LIMIT 1");
        $existing->bind_param('i', $user_id);
        $existing->execute();
        $notification_id = (int)($existing->get_result()->fetch_assoc()['notification_id'] ?? 0);
        $existing->close();
        if ($notification_id) {
            $update = $conn->prepare('UPDATE notifications SET title = ?, message = ?, link = ?, category = ?, needs_action = 1, is_read = 0, created_at = NOW() WHERE notification_id = ?');
            $category = 'evaluations';
            $update->bind_param('ssssi', $title, $message, $link, $category, $notification_id);
            $update->execute();
            $update->close();
            return;
        }
    }
    // Store role-specific inbox metadata when the optional columns are installed.
    $has_manager_fields = managerNotificationSchemaAvailable($conn);
    if ($has_manager_fields) {
        $role_stmt = $conn->prepare('SELECT role FROM users WHERE user_id = ? LIMIT 1');
        $role_stmt->bind_param('i', $user_id);
        $role_stmt->execute();
        $recipient = $role_stmt->get_result()->fetch_assoc();
        $role_stmt->close();
        if (($recipient['role'] ?? '') === 'HR Manager') {
            $category = $category ?? managerNotificationCategory($title, $message, $link);
            $needs_action = $needs_action ?? (int) managerNotificationNeedsAction($title, $message, $link);
        } elseif (($recipient['role'] ?? '') === 'HR Supervisor') {
            $category = $category ?? supervisorNotificationCategory($title, $message, $link);
            $needs_action = $needs_action ?? (int) supervisorNotificationNeedsAction($title, $message, $link);
        } elseif (($recipient['role'] ?? '') === 'HR Staff') {
            $category = $category ?? staffNotificationCategory($title, $message, $link);
            $needs_action = $needs_action ?? (int) staffNotificationNeedsAction($title, $message, $link);
        } elseif (in_array(($recipient['role'] ?? ''), ['Employee', 'President and CEO'], true)) {
            $category = $category ?? employeeNotificationCategory($title, $message, $link);
            $needs_action = $needs_action ?? (int) employeeNotificationNeedsAction($title, $message, $link);
        } elseif (($recipient['role'] ?? '') === 'Admin') {
            $category = $category ?? adminNotificationCategory($title, $message, $link);
            $needs_action = $needs_action ?? (int) adminNotificationNeedsAction($title, $message, $link);
        }
        $stmt = $conn->prepare('INSERT INTO notifications (user_id, title, message, link, category, needs_action) VALUES (?, ?, ?, ?, ?, ?)');
        $needs_action = (int) ($needs_action ?? 0);
        $stmt->bind_param('issssi', $user_id, $title, $message, $link, $category, $needs_action);
    } else {
        $stmt = $conn->prepare('INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('isss', $user_id, $title, $message, $link);
    }

    $stmt->execute();

    $stmt->close();

}

function refreshProbationaryReviewNotification($conn, int $user_id, string $link): void
{
    $title = 'Probationary Evaluation Ready for Review';
    $count = max(1, countPendingOrganizationPackagesForUser($conn, $user_id, true));
    $message = $count === 1
        ? '1 probationary employee evaluation is ready for review.'
        : "$count probationary employee evaluations are ready for review.";
    $existing = $conn->prepare('SELECT notification_id FROM notifications
        WHERE user_id = ? AND title = ? AND link = ? ORDER BY notification_id DESC LIMIT 1');
    $existing->bind_param('iss', $user_id, $title, $link);
    $existing->execute();
    $notification_id = (int)($existing->get_result()->fetch_assoc()['notification_id'] ?? 0);
    $existing->close();
    if ($notification_id > 0) {
        $update = $conn->prepare('UPDATE notifications SET message = ?, is_read = 0, created_at = NOW() WHERE notification_id = ?');
        $update->bind_param('si', $message, $notification_id);
        $update->execute();
        $update->close();
        return;
    }
    createNotification($conn, $user_id, $title, $message, $link);
}

function managerNotificationSchemaAvailable($conn): bool
{
    static $available = null;
    if ($available !== true) {
        $result = $conn->query("SHOW COLUMNS FROM notifications WHERE Field IN ('category', 'needs_action')");
        $available = $result && $result->num_rows === 2;
    }
    return $available;
}

function ensureManagerNotificationSchema($conn): bool
{
    $columns = [];
    $result = $conn->query('SHOW COLUMNS FROM notifications');
    if (!$result) return false;
    while ($row = $result->fetch_assoc()) $columns[$row['Field']] = true;
    if (!isset($columns['category']) && !$conn->query('ALTER TABLE notifications ADD COLUMN category VARCHAR(32) NULL AFTER link')) return false;
    if (!isset($columns['needs_action']) && !$conn->query('ALTER TABLE notifications ADD COLUMN needs_action TINYINT(1) NOT NULL DEFAULT 0 AFTER category')) return false;

    // Reclassify older records when rules improve; keep their read state intact.
    $legacy = $conn->query("SELECT n.notification_id, n.title, n.message, n.link, n.category, n.needs_action FROM notifications n JOIN users u ON u.user_id = n.user_id WHERE u.role = 'HR Manager'");
    if (!$legacy) return false;
    $update = $conn->prepare('UPDATE notifications SET category = ?, needs_action = ? WHERE notification_id = ?');
    while ($row = $legacy->fetch_assoc()) {
        $category = managerNotificationCategory($row['title'], $row['message'], $row['link']);
        $needs_action = (int)managerNotificationNeedsAction($row['title'], $row['message'], $row['link']);
        if ($category === $row['category'] && $needs_action === (int)$row['needs_action']) continue;
        $id = (int) $row['notification_id'];
        $update->bind_param('sii', $category, $needs_action, $id);
        $update->execute();
    }
    $update->close();
    return true;
}

function managerNotificationCategory($title, $message = '', $link = ''): string
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    $url = strtolower((string) $link);
    if (str_contains($text, 'awaiting your approval') || str_contains($text, 'pending your approval') || str_contains($text, 'review required') || str_contains($url, 'pending-approvals')) return 'approvals';
    if (str_contains($text, 'probation') || str_contains($text, 'regulariz')) return 'probation';
    if (str_contains($text, 'career movement') || str_contains($text, 'transfer') || str_contains($text, 'promotion') || str_contains($url, 'career-movements')) return 'career';
    if (str_contains($text, 'account') || str_contains($text, 'access') || str_contains($text, 'credential') || str_contains($url, 'employee-accounts')) return 'accounts';
    if (str_contains($text, 'pds') || str_contains($text, 'employee profile') || str_contains($text, 'employee record') || str_contains($url, 'review-pds')) return 'employees';
    if (str_contains($text, 'approval') || str_contains($text, 'review required') || str_contains($text, 'pending approval') || str_contains($url, 'pending-approvals')) return 'approvals';
    if (str_contains($text, 'evaluation') || str_contains($text, 'rating') || str_contains($text, 'template') || str_contains($text, 'package') || str_contains($url, 'evaluation-')) return 'evaluations';
    return 'system';
}

function managerNotificationNeedsAction($title, $message = '', $link = ''): bool
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    if (str_contains($text, 'no further hr approval is required')) return false;
    return str_contains($text, 'review required') || str_contains($text, 'waiting for your review')
        || str_contains($text, 'awaiting your approval')
        || str_contains($text, 'pending your approval') || str_contains($text, 'please review')
        || str_contains($text, 'approval required') || str_contains((string) $link, '/manager/pending-approvals');
}

/** Actionable items in the HR Manager Pending Approvals page, not unread bell messages. */
function countManagerPendingApprovals($conn): int
{
    $queries = [
        "SELECT COUNT(*) AS c FROM employee_deletion_requests WHERE status = 'Pending' AND reviewer_role = 'HR Manager'",
        "SELECT COUNT(*) AS c FROM employee_change_requests WHERE status = 'Pending'",
        "SELECT COUNT(*) AS c FROM employee_add_requests WHERE status = 'Pending'",
        "SELECT COUNT(*) AS c FROM evaluations ev JOIN employees e ON e.employee_id = ev.employee_id WHERE ev.status = 'Pending Manager' AND e.is_active = 1",
        "SELECT COUNT(*) AS c
         FROM regularization_requests rr
         JOIN employees e ON e.employee_id = rr.employee_id
         JOIN departments d ON d.department_id = e.department_id
         WHERE rr.status = 'Pending' AND d.department_name = 'Human Resources'",
    ];
    $total = 0;
    foreach ($queries as $sql) {
        try {
            $result = $conn->query($sql);
            if ($result) $total += (int)($result->fetch_assoc()['c'] ?? 0);
        } catch (Throwable $error) {
            // Older installations may not have every approval table yet.
        }
    }
    return $total;
}

function supervisorNotificationCategory($title, $message = '', $link = ''): string
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    $url = strtolower((string) $link);
    if (str_contains($url, 'pending-endorsements') || str_contains($text, 'ready for review') || str_contains($text, 'pending validation') || str_contains($text, 'review required')) return 'validations';
    if (str_contains($text, 'probation') || str_contains($text, 'regulariz')) return 'probation';
    if (str_contains($text, 'career movement') || str_contains($text, 'transfer') || str_contains($text, 'promotion') || str_contains($url, 'career-movements')) return 'career';
    if (str_contains($text, 'pds') || str_contains($text, 'employee profile') || str_contains($text, 'employee record') || str_contains($url, 'edit-employee')) return 'employees';
    if (str_contains($url, 'pending-endorsements') || str_contains($text, 'review required') || str_contains($text, 'pending validation') || str_contains($text, 'self-rating submitted') || str_contains($text, 'ready for review') || str_contains($text, 'consolidation started')) return 'validations';
    if (str_contains($text, 'evaluation') || str_contains($text, 'rating') || str_contains($text, 'template') || str_contains($text, 'package') || str_contains($url, 'evaluation-')) return 'evaluations';
    return 'system';
}

function supervisorNotificationNeedsAction($title, $message = '', $link = ''): bool
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    if (str_contains($text, 'no further hr approval is required') || str_contains($text, 'finalized')) return false;
    return str_contains((string) $link, '/supervisor/pending-endorsements')
        || str_contains($text, 'review required') || str_contains($text, 'ready for review')
        || str_contains($text, 'requires your decision') || str_contains($text, 'pending your approval')
        || str_contains($text, 'please review')
        || str_contains($text, 'consolidation started') || str_contains($text, 're-opened');
}

function ensureSupervisorNotificationSchema($conn): bool
{
    if (!ensureManagerNotificationSchema($conn)) return false;
    $legacy = $conn->query("SELECT n.notification_id, n.title, n.message, n.link, n.category, n.needs_action FROM notifications n JOIN users u ON u.user_id = n.user_id WHERE u.role = 'HR Supervisor'");
    if (!$legacy) return false;
    $update = $conn->prepare('UPDATE notifications SET category = ?, needs_action = ? WHERE notification_id = ?');
    while ($row = $legacy->fetch_assoc()) {
        $category = supervisorNotificationCategory($row['title'], $row['message'], $row['link']);
        $needs_action = (int)supervisorNotificationNeedsAction($row['title'], $row['message'], $row['link']);
        if ($category === $row['category'] && $needs_action === (int)$row['needs_action']) continue;
        $id = (int) $row['notification_id'];
        $update->bind_param('sii', $category, $needs_action, $id);
        $update->execute();
    }
    $update->close();
    return true;
}

function staffNotificationCategory($title, $message = '', $link = ''): string
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    $url = strtolower((string) $link);
    if (str_contains($text, 'career movement') || str_contains($text, 'transfer') || str_contains($text, 'promotion') || str_contains($url, 'career-movements')) return 'career';
    if (str_contains($text, 'probation') || str_contains($text, 'regulariz')) return 'probation';
    if (str_contains($text, 'template') || str_contains($url, 'template')) return 'templates';
    if (str_contains($text, 'edit request') || str_contains($text, 'employee record') || str_contains($text, 'employee profile') || str_contains($text, 'pds') || str_contains($url, 'edit-employee')) return 'records';
    if (str_contains($text, 'evaluation') || str_contains($text, 'rating') || str_contains($text, 'package') || str_contains($url, 'evaluation-') || str_contains($url, 'package-tracker')) return 'evaluations';
    return 'system';
}

function staffNotificationNeedsAction($title, $message = '', $link = ''): bool
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    return str_contains($text, 'rejected') || str_contains($text, 'returned')
        || str_contains($text, 'revision requested') || str_contains($text, 'needs revision')
        || str_contains($text, 'due soon') || str_contains($text, 'due today')
        || str_contains($text, 'overdue') || str_contains($text, 'requires your action');
}

function ensureStaffNotificationSchema($conn): bool
{
    if (!ensureManagerNotificationSchema($conn)) return false;
    $legacy = $conn->query("SELECT n.notification_id, n.title, n.message, n.link, n.category, n.needs_action FROM notifications n JOIN users u ON u.user_id = n.user_id WHERE u.role = 'HR Staff'");
    if (!$legacy) return false;
    $update = $conn->prepare('UPDATE notifications SET category = ?, needs_action = ? WHERE notification_id = ?');
    while ($row = $legacy->fetch_assoc()) {
        $category = staffNotificationCategory($row['title'], $row['message'], $row['link']);
        $needs_action = (int)staffNotificationNeedsAction($row['title'], $row['message'], $row['link']);
        if ($category === $row['category'] && $needs_action === (int)$row['needs_action']) continue;
        $id = (int) $row['notification_id'];
        $update->bind_param('sii', $category, $needs_action, $id);
        $update->execute();
    }
    $update->close();
    return true;
}

function employeeNotificationCategory($title, $message = '', $link = ''): string
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    $url = strtolower((string) $link);
    if (str_contains($text, 'probation') || str_contains($text, 'regulariz')) return 'probation';
    if (str_contains($text, 'career movement') || str_contains($text, 'transfer') || str_contains($text, 'promotion') || str_contains($url, 'my-employment')) return 'career';
    if (str_contains($url, 'branch-manager-approvals') || str_contains($url, 'team-evaluation-packages')
        || str_contains($text, 'awaiting your review') || str_contains($text, 'pending your approval')
        || str_contains($text, 'approval assignment')) return 'approvals';
    if (str_contains($text, 'evaluation') || str_contains($text, 'self-rating') || str_contains($text, 'package') || str_contains($url, 'self-rating')) return 'evaluations';
    if (str_contains($text, 'profile') || str_contains($text, 'account') || str_contains($text, 'credential') || str_contains($url, 'profile')) return 'profile';
    return 'system';
}

function employeeNotificationNeedsAction($title, $message = '', $link = ''): bool
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    return str_contains($text, 'returned for revision') || str_contains($text, 'revision requested')
        || str_contains($text, 'due soon') || str_contains($text, 'due today')
        || str_contains($text, 'overdue') || str_contains($text, 'self-rating required')
        || str_contains($text, 'pending your approval') || str_contains($text, 'awaiting your review')
        || str_contains($text, 'for your review') || str_contains($text, 'review required');
}

function ensureEmployeeNotificationSchema($conn): bool
{
    if (!ensureManagerNotificationSchema($conn)) return false;
    $legacy = $conn->query("SELECT n.notification_id, n.title, n.message, n.link, n.category, n.needs_action FROM notifications n JOIN users u ON u.user_id = n.user_id WHERE u.role IN ('Employee', 'President and CEO')");
    if (!$legacy) return false;
    $update = $conn->prepare('UPDATE notifications SET category = ?, needs_action = ? WHERE notification_id = ?');
    while ($row = $legacy->fetch_assoc()) {
        $category = employeeNotificationCategory($row['title'], $row['message'], $row['link']);
        $needs_action = (int) employeeNotificationNeedsAction($row['title'], $row['message'], $row['link']);
        if ($row['category'] === $category && (int) $row['needs_action'] === $needs_action) continue;
        $id = (int) $row['notification_id'];
        $update->bind_param('sii', $category, $needs_action, $id);
        $update->execute();
    }
    $update->close();
    return true;
}

function adminNotificationCategory($title, $message = '', $link = ''): string
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    $url = strtolower((string) $link);
    if (str_contains($text, 'account hold') || str_contains($text, 'security') || str_contains($text, 'suspicious') || str_contains($text, 'lockout')) return 'security';
    if (str_contains($url, '/admin/employee-accounts') || str_contains($url, '/admin/employee-portal-user') || str_contains($text, 'portal account') || str_contains($text, 'employee account')) return 'portal';
    if (str_contains($url, '/admin/backup') || str_contains($text, 'backup') || str_contains($text, 'restore')) return 'backups';
    if (str_contains($url, '/admin/config') || str_contains($text, 'system setting') || str_contains($text, 'configuration')) return 'settings';
    if (str_contains($text, 'career movement') || str_contains($text, 'promotion') || str_contains($text, 'transfer')) return 'career';
    if (str_contains($text, 'evaluation') || str_contains($text, 'appraisal') || str_contains($text, 'package finalized')) return 'evaluations';
    if (str_contains($text, 'audit') || str_contains($text, 'compliance') || str_contains($url, '/admin/audit-trail')) return 'audit';
    if (str_contains($text, 'employee record') || str_contains($text, 'employee profile') || str_contains($url, '/admin/members')) return 'employees';
    if (str_contains($text, 'user') || str_contains($text, 'credential') || str_contains($text, 'account') || str_contains($url, '/admin/users')) return 'accounts';
    return 'system';
}

function adminNotificationNeedsAction($title, $message = '', $link = ''): bool
{
    $text = strtolower((string) $title . ' ' . (string) $message);
    return str_contains($text, 'review required') || str_contains($text, 'requires your action')
        || str_contains($text, 'account hold') || str_contains($text, 'security alert')
        || str_contains($text, 'backup failed');
}

function ensureAdminNotificationSchema($conn): bool
{
    if (!ensureManagerNotificationSchema($conn)) return false;
    $legacy = $conn->query("SELECT n.notification_id, n.title, n.message, n.link, n.category, n.needs_action FROM notifications n JOIN users u ON u.user_id = n.user_id WHERE u.role = 'Admin'");
    if (!$legacy) return false;
    $update = $conn->prepare('UPDATE notifications SET category = ?, needs_action = ? WHERE notification_id = ?');
    if (!$update) return false;
    $valid_categories = ['security', 'accounts', 'portal', 'employees', 'evaluations', 'career', 'backups', 'settings', 'audit'];
    while ($row = $legacy->fetch_assoc()) {
        $category = in_array($row['category'], $valid_categories, true)
            ? $row['category'] : adminNotificationCategory($row['title'], $row['message'], $row['link']);
        $needs_action = max((int) $row['needs_action'], (int) adminNotificationNeedsAction($row['title'], $row['message'], $row['link']));
        if ($row['category'] === $category && (int) $row['needs_action'] === $needs_action) continue;
        $id = (int) $row['notification_id'];
        $update->bind_param('sii', $category, $needs_action, $id);
        $update->execute();
    }
    $update->close();
    return true;
}

/** Tell other active admins about an audited administrative action. */
function notifyOtherAdmins($conn, $actor_user_id, $title, $message, $link, $category): void
{
    $actor_user_id = (int) $actor_user_id;
    $recipients = $conn->query("SELECT user_id FROM users WHERE role = 'Admin' AND is_active = 1 AND deleted_at IS NULL");
    if (!$recipients) return;
    while ($recipient = $recipients->fetch_assoc()) {
        $recipient_id = (int) $recipient['user_id'];
        if ($recipient_id !== $actor_user_id) createNotification($conn, $recipient_id, $title, $message, $link, $category, 0);
    }
}

/** Notify active HR Staff of a template lifecycle event visible in their library. */
function notifyHrStaffOfTemplateChange($conn, $template_id, $event): void
{
    $template_id = (int) $template_id;
    if ($template_id <= 0) return;
    $stmt = $conn->prepare('SELECT template_name, target_department FROM evaluation_templates WHERE template_id = ? LIMIT 1');
    $stmt->bind_param('i', $template_id);
    $stmt->execute();
    $template = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$template) return;
    $event = in_array($event, ['Published', 'Updated', 'Archived', 'Restored'], true) ? $event : 'Updated';
    $name = (string) $template['template_name'];
    $department = (string) ($template['target_department'] ?: 'All Departments');
    $link = BASE_URL . ($event === 'Archived' ? '/staff/templates.php' : '/staff/view-template.php?id=' . $template_id);
    $recipients = $conn->query("SELECT user_id FROM users WHERE role = 'HR Staff' AND is_active = 1 AND deleted_at IS NULL");
    if (!$recipients) return;
    while ($recipient = $recipients->fetch_assoc()) {
        require_once __DIR__ . '/staff-employee-access.php';
        if (!staffCanManageEmployees($conn, (int) $recipient['user_id'])) continue;
        createNotification($conn, (int) $recipient['user_id'], 'Evaluation Form ' . $event,
            "{$name} ({$department}) was {$event}. Check the form library for the current version.",
            $link, 'templates', 0);
    }
}

function notifyHrStaffOfPackageProgress($conn, $package_id, $department, $stage, $returned = false): void
{
    $package_id = (int) $package_id;
    if ($package_id <= 0) return;
    $type_stmt = $conn->prepare('SELECT evaluation_type FROM evaluation_packages WHERE package_id = ? LIMIT 1');
    $type_stmt->bind_param('i', $package_id);
    $type_stmt->execute();
    $type = $type_stmt->get_result()->fetch_assoc()['evaluation_type'] ?? '';
    $type_stmt->close();
    if (in_array($type, ['Initial', 'Final'], true)) return;
    $title = $returned ? 'Evaluation Review Returned' : 'Evaluation Review Advanced';
    $message = "The {$department} evaluation review #{$package_id} was "
        . ($returned ? 'returned for revision.' : "forwarded to {$stage}.");
    $link = BASE_URL . '/staff/package-tracker.php';
    $recipients = $conn->query("SELECT user_id FROM users WHERE role = 'HR Staff' AND is_active = 1 AND deleted_at IS NULL");
    if (!$recipients) return;
    while ($recipient = $recipients->fetch_assoc()) {
        createNotification($conn, (int) $recipient['user_id'], $title, $message, $link, 'evaluations', 0);
    }
}

function ensureNotificationReminderDeliverySchema($conn): void
{
    static $ready=[];
    $key=spl_object_id($conn);
    if (isset($ready[$key])) return;
    $conn->query(file_get_contents(__DIR__.'/../database/zLAST_notification_reminder_deliveries.sql'));
    // Preserve delivery knowledge for reminders created before this change.
    $conn->query("INSERT IGNORE INTO notification_reminder_deliveries (user_id,reminder_key,delivered_at)
        SELECT user_id,SHA2(CONCAT_WS(CHAR(31),user_id,title,message,COALESCE(link,'')),256),created_at
        FROM notifications WHERE title LIKE 'Probationary % Evaluation %'
            OR title LIKE 'Your Probationary % Evaluation Is %'");
    $ready[$key]=true;
}

/** Deleting an inbox row does not reset delivery of the same reminder. */
function createProbationReminderOnce($conn, int $userId, string $title, string $message, string $link): void
{
    ensureNotificationReminderDeliverySchema($conn);
    $key=hash('sha256',implode(chr(31),[$userId,$title,$message,$link]));
    $conn->begin_transaction();
    try {
        $claim=$conn->prepare('INSERT IGNORE INTO notification_reminder_deliveries (user_id,reminder_key) VALUES (?,?)');
        $claim->bind_param('is',$userId,$key);
        $claim->execute();
        $new=$claim->affected_rows===1;
        $claim->close();
        if ($new) {
            $existing=$conn->prepare('SELECT 1 FROM notifications WHERE user_id=? AND title=? AND message=? AND link=? LIMIT 1');
            $existing->bind_param('isss',$userId,$title,$message,$link);
            $existing->execute();
            $alreadyPresent=(bool)$existing->get_result()->fetch_row();
            $existing->close();
            if (!$alreadyPresent) createNotification($conn,$userId,$title,$message,$link,'probation',1);
        }
        $conn->commit();
    } catch (Throwable $error) { $conn->rollback(); throw $error; }
}

/** One alert per milestone and staff account, generated when the staff portal is visited. */
function sendStaffProbationReminders($conn, $staff_user_id): void
{
    static $checked = [];
    $staff_user_id = (int) $staff_user_id;
    if ($staff_user_id <= 0 || isset($checked[$staff_user_id])) return;
    $checked[$staff_user_id] = true;
    if (!ensureProbationaryEvaluationSchema($conn) || !ensureStaffNotificationSchema($conn)) return;
    $employees = $conn->query("SELECT employee_id, first_name, last_name,
        CASE WHEN probationary_next_evaluation_type = 'Final' THEN 'Final' ELSE 'Initial' END AS evaluation_type,
        CASE WHEN probationary_next_evaluation_type = 'Final' THEN COALESCE(probationary_next_evaluation_due_date, DATE_ADD(hire_date, INTERVAL 5 MONTH))
             ELSE DATE_ADD(hire_date, INTERVAL 3 MONTH) END AS due_date
        FROM employees WHERE is_active = 1 AND deleted_at IS NULL AND employment_status = 'Probationary' AND hire_date IS NOT NULL");
    if (!$employees) return;
    $completed = $conn->prepare("SELECT 1 FROM evaluations WHERE employee_id = ? AND evaluation_type = ?
        AND status NOT IN ('Draft', 'Pending Self-Rating') AND deleted_at IS NULL LIMIT 1");
    $today = new DateTimeImmutable('today');
    while ($employee = $employees->fetch_assoc()) {
        $due = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $employee['due_date']);
        if (!$due) continue;
        $days = (int) $today->diff($due)->format('%r%a');
        if ($days > 7) continue;
        $employee_id = (int) $employee['employee_id'];
        $evaluation_type = (string) $employee['evaluation_type'];
        $completed->bind_param('is', $employee_id, $evaluation_type);
        $completed->execute();
        if ($completed->get_result()->fetch_assoc()) continue;
        $stage = $days < 0 ? 'Overdue' : ($days === 0 ? 'Due Today' : 'Due Soon');
        $title = "Probationary {$evaluation_type} Evaluation {$stage}";
        $link = BASE_URL . '/staff/view-employee.php?id=' . $employee_id;
        $name = trim($employee['first_name'] . ' ' . $employee['last_name']);
        $message = "{$name}'s {$evaluation_type} probationary evaluation is due on " . $due->format('M j, Y') . '. Check the employee record and evaluation tracker.';
        createProbationReminderOnce($conn,$staff_user_id,$title,$message,$link);
    }
    $completed->close();
}

/** Remind a probationary employee about their own upcoming Initial/Final evaluation. */
function sendEmployeeProbationReminder($conn, $user_id): void
{
    static $checked = [];
    $user_id = (int) $user_id;
    if ($user_id <= 0 || isset($checked[$user_id])) return;
    $checked[$user_id] = true;
    if (!ensureProbationaryEvaluationSchema($conn)) return;
    $stmt = $conn->prepare("SELECT e.employee_id,
        CASE WHEN e.probationary_next_evaluation_type = 'Final' THEN 'Final' ELSE 'Initial' END AS evaluation_type,
        CASE WHEN e.probationary_next_evaluation_type = 'Final' THEN COALESCE(e.probationary_next_evaluation_due_date, DATE_ADD(e.hire_date, INTERVAL 5 MONTH))
             ELSE DATE_ADD(e.hire_date, INTERVAL 3 MONTH) END AS due_date
        FROM users u JOIN employees e ON e.employee_id = u.employee_id
        WHERE u.user_id = ? AND u.is_active = 1 AND e.is_active = 1 AND e.deleted_at IS NULL
          AND e.employment_status = 'Probationary' AND e.hire_date IS NOT NULL LIMIT 1");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$employee) return;
    $due = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $employee['due_date']);
    if (!$due) return;
    $days = (int) (new DateTimeImmutable('today'))->diff($due)->format('%r%a');
    if ($days > 7) return;
    $employee_id = (int) $employee['employee_id'];
    $evaluation_type = (string) $employee['evaluation_type'];
    $submitted = $conn->prepare("SELECT 1 FROM evaluations WHERE employee_id = ? AND evaluation_type = ?
        AND status NOT IN ('Draft', 'Pending Self-Rating') AND deleted_at IS NULL LIMIT 1");
    $submitted->bind_param('is', $employee_id, $evaluation_type);
    $submitted->execute();
    $is_submitted = (bool) $submitted->get_result()->fetch_assoc();
    $submitted->close();
    if ($is_submitted) return;
    $stage = $days < 0 ? 'Overdue' : ($days === 0 ? 'Due Today' : 'Due Soon');
    $title = "Your Probationary {$evaluation_type} Evaluation Is {$stage}";
    $message = "Your {$evaluation_type} probationary evaluation is due on " . $due->format('M j, Y')
        . '. Check your self-rating page. If no form is available, contact HR.';
    $link = BASE_URL . '/employee/self-rating.php';
    createProbationReminderOnce($conn,$user_id,$title,$message,$link);
}

/** Create one reminder per probation milestone for the actual HR immediate head. */
function sendSupervisorProbationReminders($conn, $supervisor_user_id): void
{
    static $checked = [];
    $supervisor_user_id = (int) $supervisor_user_id;
    if ($supervisor_user_id <= 0 || isset($checked[$supervisor_user_id])) return;
    $checked[$supervisor_user_id] = true;
    if (!ensureProbationaryEvaluationSchema($conn) || !ensureSupervisorNotificationSchema($conn)) return;

    $recipient_stmt = $conn->prepare("SELECT employee_id FROM users WHERE user_id = ? AND role = 'HR Supervisor' AND is_active = 1 LIMIT 1");
    $recipient_stmt->bind_param('i', $supervisor_user_id);
    $recipient_stmt->execute();
    $recipient = $recipient_stmt->get_result()->fetch_assoc();
    $recipient_stmt->close();
    $supervisor_employee_id = (int) ($recipient['employee_id'] ?? 0);
    if (!$supervisor_employee_id) return;

    $employees = $conn->query("SELECT e.employee_id, e.first_name, e.last_name,
        CASE WHEN e.probationary_next_evaluation_type = 'Final' THEN 'Final' ELSE 'Initial' END AS evaluation_type,
        CASE WHEN e.probationary_next_evaluation_type = 'Final' THEN COALESCE(e.probationary_next_evaluation_due_date, DATE_ADD(e.hire_date, INTERVAL 5 MONTH))
             ELSE DATE_ADD(e.hire_date, INTERVAL 3 MONTH) END AS due_date
        FROM employees e JOIN departments d ON d.department_id = e.department_id
        WHERE e.is_active = 1 AND e.deleted_at IS NULL AND e.employment_status = 'Probationary'
          AND d.department_name = 'Human Resources' AND e.hire_date IS NOT NULL");
    if (!$employees) return;
    $completed = $conn->prepare("SELECT 1 FROM evaluations WHERE employee_id = ? AND evaluation_type = ?
        AND status NOT IN ('Draft', 'Pending Self-Rating') AND deleted_at IS NULL LIMIT 1");
    $today = new DateTimeImmutable('today');
    while ($employee = $employees->fetch_assoc()) {
        $route = getHRDirectReportByPosition($conn, (int) $employee['employee_id']);
        if ((int) ($route['supervisor']['supervisor_employee_id'] ?? 0) !== $supervisor_employee_id) continue;
        $due = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $employee['due_date']);
        if (!$due) continue;
        $days = (int) $today->diff($due)->format('%r%a');
        if ($days > 7) continue;
        $employee_id = (int) $employee['employee_id'];
        $evaluation_type = (string) $employee['evaluation_type'];
        $completed->bind_param('is', $employee_id, $evaluation_type);
        $completed->execute();
        if ($completed->get_result()->fetch_assoc()) continue;
        $stage = $days < 0 ? 'Overdue' : ($days === 0 ? 'Due Today' : 'Due Soon');
        $title = "Probationary {$evaluation_type} Evaluation {$stage}";
        $link = BASE_URL . '/supervisor/view-employee.php?id=' . $employee_id;
        $name = trim($employee['first_name'] . ' ' . $employee['last_name']);
        $message = "{$name}'s {$evaluation_type} probationary evaluation is due on " . $due->format('M j, Y') . '. Please check the employee profile and evaluation workflow.';
        createProbationReminderOnce($conn,$supervisor_user_id,$title,$message,$link);
    }
    $completed->close();
}

function notifyHrSupervisorOfEmployeeRecordChange($conn, $employee_id, $employee_name): void
{
    $route = getHRDirectReportByPosition($conn, (int) $employee_id);
    $supervisor_employee_id = (int) ($route['supervisor']['supervisor_employee_id'] ?? 0);
    if ($supervisor_employee_id <= 0) return;
    $role = $conn->prepare("SELECT user_id FROM users WHERE employee_id = ? AND role = 'HR Supervisor' AND is_active = 1 AND deleted_at IS NULL LIMIT 1");
    $role->bind_param('i', $supervisor_employee_id);
    $role->execute();
    $supervisor_id = (int) ($role->get_result()->fetch_assoc()['user_id'] ?? 0);
    $role->close();
    if ($supervisor_id <= 0) return;
    createNotification($conn, $supervisor_id, 'Employee Record Updated',
        "The HR Manager approved changes to {$employee_name}'s employee record. Review the updated profile if needed.",
        BASE_URL . '/supervisor/view-employee.php?id=' . (int) $employee_id, 'employees', 0);
}

/**
 * Add account-security fields without requiring a manual migration on existing installs.
 */
function ensureUserAccountSecuritySchema($conn): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    $columns = [];
    $result = $conn->query("SHOW COLUMNS FROM users");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $columns[$row['Field']] = true;
        }
    }

    $definitions = [
        'portal_login_failures' => "ALTER TABLE users ADD COLUMN portal_login_failures TINYINT UNSIGNED NOT NULL DEFAULT 0",
        'portal_locked_until' => "ALTER TABLE users ADD COLUMN portal_locked_until DATETIME NULL",
        'account_hold' => "ALTER TABLE users ADD COLUMN account_hold TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active",
        'account_hold_reason' => "ALTER TABLE users ADD COLUMN account_hold_reason TEXT NULL AFTER account_hold",
        'account_hold_at' => "ALTER TABLE users ADD COLUMN account_hold_at DATETIME NULL AFTER account_hold_reason",
        'account_hold_movement_id' => "ALTER TABLE users ADD COLUMN account_hold_movement_id INT NULL AFTER account_hold_at",
        'first_login_completed' => "ALTER TABLE users ADD COLUMN first_login_completed TINYINT(1) NOT NULL DEFAULT 0 AFTER account_hold_movement_id",
        'must_change_password' => "ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER first_login_completed",
    ];

    foreach ($definitions as $column => $sql) {
        if (!isset($columns[$column]) && !$conn->query($sql)) {
            error_log("Unable to add users.{$column}: " . $conn->error);
            return false;
        }
    }

    $ensured = true;
    return true;
}

/**
 * Store each HRIS user's preferred desktop sidebar collapse presentation.
 */
function ensureSidebarCollapsePreferenceSchema($conn): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    $result = $conn->query("SHOW COLUMNS FROM users LIKE 'sidebar_collapse_mode'");
    if (!$result) {
        error_log('Unable to inspect sidebar preference column: ' . $conn->error);
        return false;
    }

    if ($result->num_rows === 0) {
        $sql = "ALTER TABLE users ADD COLUMN sidebar_collapse_mode ENUM('hidden', 'compact') NOT NULL DEFAULT 'hidden' AFTER must_change_password";
        if (!$conn->query($sql)) {
            error_log('Unable to add users.sidebar_collapse_mode: ' . $conn->error);
            return false;
        }
    }

    $ensured = true;
    return true;
}



/**

 * Resolve the preferred linked user account for a specific portal context.

 * For the employee portal, only the explicit Employee account should be used.

 */

function getPreferredLinkedUserId($conn, $employee_id, $context = 'employee_portal')
{

    $employee_id = (int) $employee_id;

    if ($employee_id <= 0) {

        return null;

    }



    if ($context === 'employee_portal') {

        $stmt = $conn->prepare("

            SELECT user_id

            FROM users

            WHERE employee_id = ? AND role = 'Employee' AND is_active = 1

            ORDER BY user_id ASC

            LIMIT 1

        ");

    } else {

        $stmt = $conn->prepare("

            SELECT user_id

            FROM users

            WHERE employee_id = ? AND is_active = 1

            ORDER BY user_id ASC

            LIMIT 1

        ");

    }



    $stmt->bind_param("i", $employee_id);

    $stmt->execute();

    $result = $stmt->get_result()->fetch_assoc();

    $stmt->close();



    return $result ? (int) $result['user_id'] : null;

}



/**

 * Log an audit event

 */

function ensureAuditTrailSchema($conn): bool
{
    static $checked = false;
    if ($checked) {
        return true;
    }

    try {
        $columns = [
            'module_name' => "VARCHAR(100) NULL AFTER entity_type",
            'target_employee_id' => "INT NULL AFTER entity_id",
            'previous_value' => "TEXT NULL AFTER details",
            'new_value' => "TEXT NULL AFTER previous_value",
            'branch_id' => "INT NULL AFTER new_value",
            'department_id' => "INT NULL AFTER branch_id",
            'user_agent' => "VARCHAR(500) NULL AFTER ip_address",
            'action_status' => "ENUM('Successful','Failed','Cancelled') NOT NULL DEFAULT 'Successful' AFTER user_agent",
        ];

        foreach ($columns as $column => $definition) {
            $escaped = $conn->real_escape_string($column);
            $exists = $conn->query("SHOW COLUMNS FROM audit_logs LIKE '{$escaped}'")->num_rows > 0;
            if (!$exists) {
                $conn->query("ALTER TABLE audit_logs ADD COLUMN {$column} {$definition}");
            }
        }
        $checked = true;
        return true;
    } catch (Throwable $e) {
        error_log('Audit trail schema upgrade failed: ' . $e->getMessage());
        return false;
    }
}

function logAudit($conn, $user_id, $action_type, $entity_type, $entity_id = null, $details = null, array $context = [])
{
    ensureAuditTrailSchema($conn);

    // Ensure user_id actually exists to avoid Foreign Key constraint errors (e.g. after DB reset)

    $stmt = $conn->prepare("SELECT user_id FROM users WHERE user_id = ?");

    $stmt->bind_param("i", $user_id);

    $stmt->execute();

    $user_exists = $stmt->get_result()->num_rows > 0;

    $stmt->close();



    if (!$user_exists) {

        $user_id = null; // Record as system/unknown if user doesn't exist

    }



    // REMOTE_ADDR is the address observed by the server. Forwarded headers are
    // intentionally not trusted here because clients can spoof them.
    $ip = $context['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? null);
    $user_agent = substr($context['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown device'), 0, 500);
    $module = $context['module'] ?? auditModuleForEntity($entity_type);
    $target_employee_id = $context['target_employee_id'] ?? (strcasecmp($entity_type, 'Employee') === 0 ? $entity_id : null);
    $previous_value = $context['previous_value'] ?? null;
    $new_value = $context['new_value'] ?? null;
    $branch_id = $context['branch_id'] ?? null;
    $department_id = $context['department_id'] ?? null;
    $action_status = $context['status'] ?? 'Successful';
    if (!in_array($action_status, ['Successful', 'Failed', 'Cancelled'], true)) {
        $action_status = 'Successful';
    }

    $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action_type, entity_type, module_name, entity_id, target_employee_id, details, previous_value, new_value, branch_id, department_id, ip_address, user_agent, action_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("isssiisssiisss", $user_id, $action_type, $entity_type, $module, $entity_id, $target_employee_id, $details, $previous_value, $new_value, $branch_id, $department_id, $ip, $user_agent, $action_status);

    $stmt->execute();

    $stmt->close();

}

/** Record a login outcome for the admin audit trail without ever storing credentials. */
function logLoginAudit($conn, $identifier, $portal, $status, $reason = '', $user_id = null): void
{
    $identifier = trim((string)$identifier);
    $user = null;
    if ($user_id) {
        $stmt = $conn->prepare("SELECT u.user_id, u.employee_id, u.username, u.full_name, u.role, u.branch_id, e.department_id
            FROM users u LEFT JOIN employees e ON e.employee_id = u.employee_id WHERE u.user_id = ? LIMIT 1");
        $stmt->bind_param('i', $user_id);
    } elseif ($identifier !== '') {
        $stmt = $conn->prepare("SELECT u.user_id, u.employee_id, u.username, u.full_name, u.role, u.branch_id, e.department_id
            FROM users u LEFT JOIN employees e ON e.employee_id = u.employee_id WHERE BINARY u.username = ? LIMIT 1");
        $stmt->bind_param('s', $identifier);
    } else {
        $stmt = null;
    }
    if ($stmt) {
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }

    $actor_id = $user ? (int)$user['user_id'] : null;
    $display_identifier = $identifier !== '' ? $identifier : '[not provided]';
    $details = "Portal: {$portal}; account: {$display_identifier}; result: {$status}.";
    if ($reason !== '') $details .= ' Reason: ' . preg_replace('/[\r\n]+/', ' ', trim($reason)) . '.';
    $forwarded = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $details .= ' Forwarded-for header (unverified): ' . substr(preg_replace('/[\r\n]+/', ' ', $forwarded), 0, 200) . '.';
    }

    $context = [
        'module' => 'Authentication & Access',
        'status' => $status,
        'target_employee_id' => $user['employee_id'] ?? null,
        'branch_id' => $user['branch_id'] ?? null,
        'department_id' => $user['department_id'] ?? null,
    ];
    logAudit($conn, $actor_id, 'LOGIN', 'Authentication', $actor_id, $details, $context);
}

function auditModuleForEntity($entity_type): string
{
    $entity = strtolower($entity_type);
    if (str_contains($entity, 'authentication')) return 'Authentication & Access';
    if (str_contains($entity, 'evaluation')) return 'Performance & Evaluation';
    if (str_contains($entity, 'career') || str_contains($entity, 'movement')) return 'Career Progression';
    if (str_contains($entity, 'user') || str_contains($entity, 'permission') || str_contains($entity, 'role')) return 'User & Access Management';
    if (str_contains($entity, 'employee') || str_contains($entity, 'pds')) return 'Employee Management';
    if (str_contains($entity, 'branch') || str_contains($entity, 'department') || str_contains($entity, 'position') || str_contains($entity, 'organization') || str_contains($entity, 'backup') || str_contains($entity, 'setting') || str_contains($entity, 'config')) return 'System Administration';
    return 'System Activity';
}



/**

 * Get unread notification count for current user, filtered by portal context

 * @param string $context 'employee' or 'hr'

 */

function getUnreadNotificationCount($conn, $user_id, $context = null)
{

    $sql = "SELECT COUNT(*) as count FROM notifications WHERE user_id = ? AND is_read = 0";

    $sql .= notificationRouteRepairDuplicateFilterSql();

    if ($context === 'employee') {

        $sql .= " AND (link LIKE '%/employee/%' OR link IS NULL OR link = '')";

    } elseif ($context === 'hr') {
        $sql .= " AND (link NOT LIKE '%/employee/%' OR link LIKE '%/employee/team-evaluation%' OR link LIKE '%/employee/package-member%' OR link IS NULL OR link = '')";
    }



    $stmt = $conn->prepare($sql);

    $stmt->bind_param("i", $user_id);

    $stmt->execute();

    $result = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return $result['count'];

}



/**

 * Get recent notifications for a user, filtered by portal context

 * @param string $context 'employee' or 'hr'

 */

function getRecentNotifications($conn, $user_id, $limit = 5, $context = null)
{

    $sql = "SELECT * FROM notifications WHERE user_id = ?";

    $sql .= notificationRouteRepairDuplicateFilterSql();

    if ($context === 'employee') {

        $sql .= " AND (link LIKE '%/employee/%' OR link IS NULL OR link = '')";

    } elseif ($context === 'hr') {
        $sql .= " AND (link NOT LIKE '%/employee/%' OR link LIKE '%/employee/team-evaluation%' OR link LIKE '%/employee/package-member%' OR link IS NULL OR link = '')";
    }

    $sql .= " ORDER BY created_at DESC LIMIT ?";



    $stmt = $conn->prepare($sql);

    $stmt->bind_param("ii", $user_id, $limit);

    $stmt->execute();

    $result = $stmt->get_result();

    $notifications = [];

    while ($row = $result->fetch_assoc()) {

        $row = normalizeQuarterlyReviewNotification($row);

        $notifications[] = $row;

    }

    $stmt->close();

    return $notifications;

}

function normalizeQuarterlyReviewNotification(array $row): array
{
    if (in_array($row['title'] ?? '', ['Quarterly self-rating submitted', 'Quarterly 360 rating available'], true)
        && str_contains((string)($row['link'] ?? ''), '/employee/performance-evaluation.php')) {
        $row['title'] = 'Quarterly review tasks';
        $row['message'] = 'Employees submitted Quarterly self-ratings. Open Performance Evaluation to review pending KRA and 360 rating tasks.';
        $row['link'] = explode('?', $row['link'], 2)[0] . '?category=quarterly&view=peers';
    }
    return $row;
}

/** Hide legacy duplicate notices previously emitted by repeated non-HR route repairs. */
function notificationRouteRepairDuplicateFilterSql(): string
{
    return " AND (title <> 'Probationary evaluation ready for review'
        OR message <> 'A non-HR probationary evaluation is awaiting its assigned reporting-line reviewer.'
        OR notification_id = (SELECT MAX(duplicate.notification_id) FROM notifications duplicate
            WHERE duplicate.user_id = notifications.user_id
              AND duplicate.title = notifications.title
              AND duplicate.message = notifications.message
              AND duplicate.link <=> notifications.link))
        AND (title NOT IN ('Quarterly review tasks', 'Quarterly self-rating submitted', 'Quarterly 360 rating available')
            OR notification_id = (SELECT MAX(quarterly_notice.notification_id) FROM notifications quarterly_notice
                WHERE quarterly_notice.user_id = notifications.user_id
                  AND quarterly_notice.title IN ('Quarterly review tasks', 'Quarterly self-rating submitted', 'Quarterly 360 rating available')))";
}

/**
 * Get category icon and CSS class for a notification title
 */
function getNotifIconInfo($title, $category = '')
{
    $t = strtolower($title ?? '');
    $category = strtolower($category ?? '');
    if (str_contains($t, 'failed login') || str_contains($t, 'security alert') || str_contains($t, 'account hold') || str_contains($t, 'access denied')) {
        return ['icon' => 'fas fa-shield-halved', 'class' => 'security'];
    }
    if (str_contains($t, 'successful login') || str_contains($t, 'signed in')) {
        return ['icon' => 'fas fa-right-to-bracket', 'class' => 'login'];
    }
    if (str_contains($t, 'kra review') || str_contains($t, 'kra approval')) {
        return ['icon' => 'fas fa-bullseye', 'class' => 'kra'];
    }
    if (str_contains($t, 'approved') || str_contains($t, 'approval') || str_contains($t, 'confirmed') || str_contains($t, 'endorsed')) {
        return ['icon' => 'fas fa-check-circle', 'class' => 'approve'];
    }
    if (str_contains($t, 'rejected') || str_contains($t, 'reject')) {
        return ['icon' => 'fas fa-times-circle', 'class' => 'reject'];
    }
    if (str_contains($t, 'returned') || str_contains($t, 'revision')) {
        return ['icon' => 'fas fa-undo-alt', 'class' => 'return'];
    }
    if (str_contains($t, '360') || str_contains($t, 'peer rating')) {
        return ['icon' => 'fas fa-users', 'class' => 'peer'];
    }
    if (str_contains($t, 'self-rating') || str_contains($t, 'self rating')) {
        return ['icon' => 'fas fa-star', 'class' => 'self-rating'];
    }
    if (str_contains($t, 'probation') || $category === 'probation') {
        return ['icon' => 'fas fa-user-clock', 'class' => 'probation'];
    }
    if (str_contains($t, 'evaluation') || str_contains($t, 'validation') || str_contains($t, 'rating') || str_contains($t, 'pending')) {
        return ['icon' => 'fas fa-clipboard-check', 'class' => 'eval'];
    }
    $category_icons = [
        'security' => ['fas fa-shield-halved', 'security'],
        'accounts' => ['fas fa-user-shield', 'accounts'],
        'portal' => ['fas fa-id-card', 'accounts'],
        'employees' => ['fas fa-users', 'employees'],
        'evaluations' => ['fas fa-clipboard-check', 'eval'],
        'career' => ['fas fa-arrow-trend-up', 'career'],
        'backups' => ['fas fa-database', 'backups'],
        'settings' => ['fas fa-gear', 'settings'],
        'audit' => ['fas fa-clock-rotate-left', 'audit'],
    ];
    if (isset($category_icons[$category])) {
        return ['icon' => $category_icons[$category][0], 'class' => $category_icons[$category][1]];
    }
    return ['icon' => 'fas fa-bell', 'class' => 'system'];
}

/**
 * Format relative time ago for notifications
 */
function timeAgoFormat($datetime)
{
    if (empty($datetime)) return '';
    $time = strtotime($datetime);
    $diff = time() - $time;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M d, Y', $time);
}



/**

 * Format date for display

 */

function formatDate($date, $format = 'M d, Y')
{

    if (empty($date))

        return 'N/A';

    return date($format, strtotime($date));

}



/**

 * Format datetime for display

 */

function formatDateTime($datetime, $format = 'M d, Y h:i A')
{

    if (empty($datetime))

        return 'N/A';

    return date($format, strtotime($datetime));

}



/**

 * Get performance level badge class

 */

function getPerformanceBadgeClass($level)
{

    switch ($level) {

        case 'Outstanding':

            return 'bg-success';

        case 'Exceeds Expectations':

            return 'bg-info';

        case 'Meets Expectations':

            return 'bg-warning text-dark';

        case 'Needs Improvement':

            return 'bg-danger';

        // Legacy support

        case 'Excellent':

            return 'bg-success';

        case 'Above Average':

            return 'bg-info';

        case 'Average':

            return 'bg-warning text-dark';

        default:

            return 'bg-secondary';

    }

}



/**

 * Get status badge class

 */

function getStatusBadgeClass($status)
{

    switch ($status) {

        case 'Draft':

            return 'bg-secondary';

        case 'Pending Self-Rating':

            return 'bg-primary';

        case 'Pending Dept Supervisor':

            return 'bg-warning text-dark';

        case 'Pending Dept Manager':

            return 'bg-info text-dark';

        case 'Pending Supervisor':

            return 'bg-warning text-dark';

        case 'Pending HR Consolidation':

            return 'bg-warning text-dark';

        case 'Pending Manager':

            return 'bg-info';

        case 'Supervisor Confirmed':

            return 'bg-info text-dark';

        case 'Approved':

            return 'bg-success';

        case 'Rejected':

            return 'bg-danger';

        case 'Returned':

            return 'bg-purple';

        default:

            return 'bg-secondary';

    }

}



/**

 * Calculate performance level based on score

 */

function getPerformanceLevel($score)
{

    // HRD Form-013.01 rating scale (1.00-4.00)

    if ($score >= 3.60)

        return 'Outstanding';

    if ($score >= 2.60)

        return 'Exceeds Expectations';

    if ($score >= 2.00)

        return 'Meets Expectations';

    return 'Needs Improvement';

}

/**
 * Return the hex color for a given performance level.
 * Outstanding        → #198754 (Green)
 * Exceeds Expectations → #0DCAF0 (Cyan/Info)
 * Meets Expectations → #FFC107 (Yellow/Warning)
 * Needs Improvement  → #DC3545 (Red/Danger)
 */
function getPerformanceLevelColor(string $level): string
{
    $map = [
        'Outstanding'          => '#198754',
        'Exceeds Expectations' => '#0DCAF0',
        'Meets Expectations'   => '#FFC107',
        'Needs Improvement'    => '#DC3545',
    ];
    return $map[$level] ?? '#6c757d';
}

/**
 * Return a Bootstrap badge class for a performance level.
 */
function getPerformanceLevelBadgeClass(string $level): string
{
    $map = [
        'Outstanding'          => 'bg-success',
        'Exceeds Expectations' => 'bg-info text-dark',
        'Meets Expectations'   => 'bg-warning text-dark',
        'Needs Improvement'    => 'bg-danger',
    ];
    return $map[$level] ?? 'bg-secondary';
}



/**
 * Calculate evaluation total using section weights (KRA% + Behavior%).
 *
 * Each KRA item carries a weight % (summing to 100% in Section I).
 * Shared core values ratings are averaged across all Section II items.
 *
 *   KRA Subtotal = Sigma(KRA Item Weight x Rating) / 100
 *   Shared Core Values Avg = Sigma(Shared Core Values Ratings) / Total Shared Core Values Items
 *   Final Score  = (KRA Subtotal x KRA%) + (Shared Core Values Avg x Shared Core Values%)
 *
 * $kra_weight and $behavior_weight are the template section percentages (typically 80 and 20).
 *
 * Examples (80% KRA / 20% Behavior):
 *   Perfect KRA (4.0) and Perfect behavior (4.0) -> (4.0 x 0.80) + (4.0 x 0.20) = 4.00  -> Outstanding
 *   Perfect KRA (4.0) and Avg behavior    (2.0) -> (4.0 x 0.80) + (2.0 x 0.20) = 3.60
 */
function calculateEvalTotal($kra_subtotal, $behavior_average, $kra_weight = 80, $behavior_weight = 20)
{
    return round(($kra_subtotal * $kra_weight / 100) + ($behavior_average * $behavior_weight / 100), 2);
}



/**

 * Redirect with a flash message

 */

function redirectWith($url, $type, $message)
{

    $_SESSION['flash_type'] = $type;

    $_SESSION['flash_message'] = $message;

    header("Location: " . $url);

    exit();

}



function getCareerProgressionMovementColumns($conn)
{
    $columns = [];
    try {
        $result = $conn->query("SHOW COLUMNS FROM career_movements");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $columns[$row['Field']] = true;
            }
            $result->free();
        }
    } catch (mysqli_sql_exception $e) {
        return [];
    }
    return $columns;
}



function ensureCareerProgressionMovements($conn)
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {

        $conn->query("

            CREATE TABLE IF NOT EXISTS career_movements (

                movement_id INT AUTO_INCREMENT PRIMARY KEY,

                employee_id INT NOT NULL,

                movement_type ENUM('Promotion', 'Transfer', 'Demotion', 'Role Change') NOT NULL,

                previous_position VARCHAR(100) NULL,

                new_position VARCHAR(100) NOT NULL,

                previous_branch_id INT NULL,

                new_branch_id INT NULL,

                effective_date DATE NOT NULL,

                reason TEXT NULL,

                logged_by INT NULL,

                approved_by INT NULL,

                decision_date DATETIME NULL,

                manager_comments TEXT NULL,

                approval_status ENUM('Pending', 'Approved', 'Rejected') DEFAULT 'Pending',

                is_applied TINYINT(1) DEFAULT 0,

                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

                CONSTRAINT fk_career_progression_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,

                CONSTRAINT fk_career_progression_logger FOREIGN KEY (logged_by) REFERENCES users(user_id) ON DELETE SET NULL,

                CONSTRAINT fk_career_progression_approver FOREIGN KEY (approved_by) REFERENCES users(user_id) ON DELETE SET NULL,

                CONSTRAINT fk_career_progression_prev_branch FOREIGN KEY (previous_branch_id) REFERENCES branches(branch_id) ON DELETE SET NULL,

                CONSTRAINT fk_career_progression_new_branch FOREIGN KEY (new_branch_id) REFERENCES branches(branch_id) ON DELETE SET NULL

            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4

        ");



        $columns = getCareerProgressionMovementColumns($conn);

        $optional_columns = [

            'decision_date' => "ALTER TABLE career_movements ADD COLUMN decision_date DATETIME NULL AFTER approved_by",

            'manager_comments' => "ALTER TABLE career_movements ADD COLUMN manager_comments TEXT NULL AFTER decision_date",

            'is_applied' => "ALTER TABLE career_movements ADD COLUMN is_applied TINYINT(1) DEFAULT 0 AFTER approval_status",

            'initiated_by_name' => "ALTER TABLE career_movements ADD COLUMN initiated_by_name VARCHAR(100) NULL AFTER reason",

            'initiated_by_role' => "ALTER TABLE career_movements ADD COLUMN initiated_by_role VARCHAR(50) NULL AFTER initiated_by_name",

            'initiated_via' => "ALTER TABLE career_movements ADD COLUMN initiated_via ENUM('Memo','Email','Verbal','Letter','Meeting','Employee Portal') NULL AFTER initiated_by_role",

            'request_source' => "ALTER TABLE career_movements ADD COLUMN request_source ENUM('HR Portal','Employee Portal') DEFAULT 'HR Portal' AFTER initiated_via",

            'previous_department_name' => "ALTER TABLE career_movements ADD COLUMN previous_department_name VARCHAR(150) NULL AFTER new_branch_id",

            'new_department_name' => "ALTER TABLE career_movements ADD COLUMN new_department_name VARCHAR(150) NULL AFTER previous_department_name",

        ];



        foreach ($optional_columns as $column => $sql) {

            if (!isset($columns[$column])) {

                $conn->query($sql);

            }

        }

        $new_portal_columns = [

            'portal_workflow_stage' =>
                "ALTER TABLE career_movements ADD COLUMN portal_workflow_stage
                 ENUM('Pending_Branch_Manager','Pending_HR_Supervisor','Pending_HR_Manager','Approved','Rejected')
                 NULL DEFAULT NULL AFTER request_source",

            'branch_manager_approved_by' =>
                "ALTER TABLE career_movements ADD COLUMN branch_manager_approved_by INT NULL AFTER portal_workflow_stage",

            'branch_manager_decision_date' =>
                "ALTER TABLE career_movements ADD COLUMN branch_manager_decision_date DATETIME NULL AFTER branch_manager_approved_by",

            'branch_manager_comments' =>
                "ALTER TABLE career_movements ADD COLUMN branch_manager_comments TEXT NULL AFTER branch_manager_decision_date",

            'hr_supervisor_approved_by' =>
                "ALTER TABLE career_movements ADD COLUMN hr_supervisor_approved_by INT NULL AFTER branch_manager_comments",

            'hr_supervisor_decision_date' =>
                "ALTER TABLE career_movements ADD COLUMN hr_supervisor_decision_date DATETIME NULL AFTER hr_supervisor_approved_by",

            'hr_supervisor_comments' =>
                "ALTER TABLE career_movements ADD COLUMN hr_supervisor_comments TEXT NULL AFTER hr_supervisor_decision_date",

        ];

        $columns = getCareerProgressionMovementColumns($conn);

        foreach ($new_portal_columns as $column => $sql) {

            if (!isset($columns[$column])) {

                $conn->query($sql);

            }

        }

    } catch (mysqli_sql_exception $e) {

        error_log('ensureCareerProgressionMovements error: ' . $e->getMessage());

        return false;

    }



    $ensured = true;

    return true;

}



/** Employee-submitted, read-only profile correction reports for HR follow-up. */
function ensureEmployeeProfileCorrectionRequests($conn): bool
{
    static $ready = false;
    if ($ready) return true;
    $ready = (bool) $conn->query("CREATE TABLE IF NOT EXISTS employee_profile_correction_requests (
        request_id INT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        submitted_by INT NOT NULL,
        field_key VARCHAR(50) NOT NULL,
        description TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_profile_correction_employee (employee_id, created_at),
        CONSTRAINT fk_profile_correction_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,
        CONSTRAINT fk_profile_correction_submitter FOREIGN KEY (submitted_by) REFERENCES users(user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$ready) return false;
    $column = $conn->query("SHOW COLUMNS FROM employee_profile_correction_requests LIKE 'description'");
    if (!$column || $column->num_rows === 0) {
        $ready = (bool) $conn->query('ALTER TABLE employee_profile_correction_requests ADD COLUMN description TEXT NULL AFTER field_key');
    }
    return $ready;
}

/**
 * Ensures the employee_change_requests table exists (auto-migration).
 */
function ensureEmployeeChangeRequests($conn)
{
    static $ecr_ensured = false;
    if ($ecr_ensured) return true;
    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS employee_change_requests (
                request_id    INT AUTO_INCREMENT PRIMARY KEY,
                employee_id   INT NOT NULL,
                submitted_by  INT NOT NULL,
                changes_json  LONGTEXT NOT NULL,
                change_summary TEXT NULL,
                status        ENUM('Pending','Approved','Rejected') DEFAULT 'Pending',
                reviewed_by   INT NULL,
                reviewed_at   DATETIME NULL,
                manager_notes TEXT NULL,
                created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_ecr_employee  FOREIGN KEY (employee_id)  REFERENCES employees(employee_id) ON DELETE CASCADE,
                CONSTRAINT fk_ecr_submitter FOREIGN KEY (submitted_by) REFERENCES users(user_id) ON DELETE CASCADE,
                CONSTRAINT fk_ecr_reviewer  FOREIGN KEY (reviewed_by)  REFERENCES users(user_id) ON DELETE SET NULL,
                INDEX idx_ecr_status (status, employee_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $ecr_ensured = true;
        return true;
    } catch (mysqli_sql_exception $e) {
        return false;
    }
}

/**
 * Applies an approved employee change request JSON diff to the live employee record.
 * Handles the main employees table and all sub-tables.
 * Returns true on success, false on failure.
 */
function applyEmployeeChangeRequest($conn, $request_id)
{
    $stmt = $conn->prepare("SELECT * FROM employee_change_requests WHERE request_id = ? AND status = 'Approved' LIMIT 1");
    $stmt->bind_param("i", $request_id);
    $stmt->execute();
    $req = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$req) return false;

    $eid        = (int) $req['employee_id'];
    $changes    = json_decode($req['changes_json'], true);
    if (!$changes || !is_array($changes)) return false;

    // ── 1. Main employees table flat fields ──────────────────────────────────
    $emp_fields = [
        'employee_code','first_name','last_name','middle_name','name_extension',
        'date_of_birth','place_of_birth','gender','civil_status',
        'hire_date','job_title','job_title_id','department_id','rank_category_id','branch_id',
        'employment_status','employment_type','contract_start_date','contract_end_date','is_active',
    ];
    $set_parts = []; $set_vals = []; $set_types = '';
    foreach ($emp_fields as $f) {
        if (array_key_exists($f, $changes)) {
            $set_parts[] = "`$f` = ?";
            $set_vals[]  = $changes[$f]['new'];
            $set_types  .= 's';
        }
    }
    if ($set_parts) {
        $set_vals[] = $eid; $set_types .= 'i';
        $sql = "UPDATE employees SET " . implode(', ', $set_parts) . " WHERE employee_id = ?";
        $u = $conn->prepare($sql);
        $u->bind_param($set_types, ...$set_vals);
        $u->execute(); $u->close();
    }

    // ── 2. employee_details ──────────────────────────────────────────────────
    $det_fields = ['height_m','weight_kg','blood_type','citizenship'];
    $det_vals = [];
    foreach ($det_fields as $f) {
        $det_vals[$f] = isset($changes[$f]) ? $changes[$f]['new'] : null;
    }
    if (array_intersect_key($changes, array_flip($det_fields))) {
        // Fetch current to fill missing
        $cur = $conn->query("SELECT * FROM employee_details WHERE employee_id=$eid")->fetch_assoc() ?? [];
        $h = $det_vals['height_m'] ?? ($cur['height_m'] ?? null);
        $w = $det_vals['weight_kg'] ?? ($cur['weight_kg'] ?? null);
        $b = $det_vals['blood_type'] ?? ($cur['blood_type'] ?? null);
        $c = $det_vals['citizenship'] ?? ($cur['citizenship'] ?? 'Filipino');
        $u = $conn->prepare("REPLACE INTO employee_details (employee_id,height_m,weight_kg,blood_type,citizenship) VALUES (?,?,?,?,?)");
        $u->bind_param("iddss", $eid, $h, $w, $b, $c); $u->execute(); $u->close();
    }

    // ── 3. employee_government_ids ───────────────────────────────────────────
    $gov_fields = ['sss_number','philhealth_number','pagibig_number','tin_number'];
    if (array_intersect_key($changes, array_flip($gov_fields))) {
        $cur = $conn->query("SELECT * FROM employee_government_ids WHERE employee_id=$eid")->fetch_assoc() ?? [];
        $s = isset($changes['sss_number']) ? $changes['sss_number']['new'] : ($cur['sss_number'] ?? '');
        $p = isset($changes['philhealth_number']) ? $changes['philhealth_number']['new'] : ($cur['philhealth_number'] ?? '');
        $g = isset($changes['pagibig_number']) ? $changes['pagibig_number']['new'] : ($cur['pagibig_number'] ?? '');
        $t = isset($changes['tin_number']) ? $changes['tin_number']['new'] : ($cur['tin_number'] ?? '');
        $u = $conn->prepare("REPLACE INTO employee_government_ids (employee_id,sss_number,philhealth_number,pagibig_number,tin_number) VALUES (?,?,?,?,?)");
        $u->bind_param("issss", $eid, $s, $p, $g, $t); $u->execute(); $u->close();
    }

    // ── 4. employee_contacts ─────────────────────────────────────────────────
    $con_fields = ['telephone_number','mobile_number','personal_email'];
    if (array_intersect_key($changes, array_flip($con_fields))) {
        $cur = $conn->query("SELECT * FROM employee_contacts WHERE employee_id=$eid")->fetch_assoc() ?? [];
        $tel = isset($changes['telephone_number']) ? $changes['telephone_number']['new'] : ($cur['telephone_number'] ?? '');
        $mob = isset($changes['mobile_number']) ? $changes['mobile_number']['new'] : ($cur['mobile_number'] ?? '');
        $eml = isset($changes['personal_email']) ? $changes['personal_email']['new'] : ($cur['personal_email'] ?? null);
        $u = $conn->prepare("REPLACE INTO employee_contacts (employee_id,telephone_number,mobile_number,personal_email) VALUES (?,?,?,?)");
        $u->bind_param("isss", $eid, $tel, $mob, $eml); $u->execute(); $u->close();
    }

    // ── 5. employee_addresses (residential + permanent) ──────────────────────
    $addr_pfxs = ['res_','perm_'];
    $addr_types = ['res_' => 'Residential', 'perm_' => 'Permanent'];
    $addr_subs  = ['region','house_no','street','subdivision','barangay','city','province','zip_code'];
    foreach ($addr_pfxs as $pfx) {
        $changed_addr = false;
        foreach ($addr_subs as $sub) { if (isset($changes[$pfx.$sub])) { $changed_addr = true; break; } }
        if ($changed_addr) {
            $cur = $conn->query("SELECT * FROM employee_addresses WHERE employee_id=$eid AND address_type='" . $addr_types[$pfx] . "'")->fetch_assoc() ?? [];
            $vals = [];
            foreach ($addr_subs as $sub) {
                $vals[$sub] = isset($changes[$pfx.$sub]) ? $changes[$pfx.$sub]['new'] : ($cur[$sub] ?? '');
            }
            $conn->query("DELETE FROM employee_addresses WHERE employee_id=$eid AND address_type='" . $addr_types[$pfx] . "'");
            if (!empty($vals['street']) || !empty($vals['city']) || !empty($vals['province'])) {
                $u = $conn->prepare("INSERT INTO employee_addresses (employee_id,address_type,region,house_no,street,subdivision,barangay,city,province,zip_code) VALUES (?,?,?,?,?,?,?,?,?,?)");
                $t = $addr_types[$pfx];
                $u->bind_param("isssssssss", $eid, $t, $vals['region'], $vals['house_no'], $vals['street'], $vals['subdivision'], $vals['barangay'], $vals['city'], $vals['province'], $vals['zip_code']);
                $u->execute(); $u->close();
            }
        }
    }

    // ── 6. emergency contact ─────────────────────────────────────────────────
    $emg_fields = ['emergency_contact_name','emergency_contact_relationship','emergency_contact_number'];
    if (array_intersect_key($changes, array_flip($emg_fields))) {
        $cur = $conn->query("SELECT * FROM employee_emergency_contacts WHERE employee_id=$eid AND is_primary=1 LIMIT 1")->fetch_assoc() ?? [];
        $en = isset($changes['emergency_contact_name']) ? $changes['emergency_contact_name']['new'] : ($cur['contact_name'] ?? '');
        $er = isset($changes['emergency_contact_relationship']) ? $changes['emergency_contact_relationship']['new'] : ($cur['relationship'] ?? '');
        $ec = isset($changes['emergency_contact_number']) ? $changes['emergency_contact_number']['new'] : ($cur['contact_number'] ?? '');
        if (!empty($cur['emergency_id'])) {
            $u = $conn->prepare("UPDATE employee_emergency_contacts SET contact_name=?, relationship=?, contact_number=? WHERE emergency_id=?");
            $u->bind_param("sssi", $en, $er, $ec, $cur['emergency_id']);
            $u->execute();
            $u->close();
        } else {
            $u = $conn->prepare("INSERT INTO employee_emergency_contacts (employee_id,contact_name,relationship,contact_number,is_primary) VALUES (?,?,?,?,1)");
            $u->bind_param("isss", $eid, $en, $er, $ec);
            $u->execute();
            $u->close();
        }
    }

    // Record into employee_edit_history
    $reviewer_id = (int)($req['reviewed_by'] ?? $_SESSION['user_id'] ?? 0);
    $summary = $req['change_summary'] ?: 'Applied approved employee edit request';
    
    $formatted_changes = [];
    foreach ($changes as $k => $c) {
        if (is_array($c) && array_key_exists('old', $c) && array_key_exists('new', $c)) {
            $formatted_changes[$k] = [
                'label' => ucwords(str_replace('_', ' ', $k)),
                'old' => (string)($c['old'] ?? ''),
                'new' => (string)($c['new'] ?? '')
            ];
        }
    }
    
    ensureEmployeeEditHistorySchema($conn);
    $editor_name = 'HR Manager (Approved Request)';
    $editor_role = 'HR Manager';
    if ($reviewer_id > 0) {
        $u_stmt = $conn->prepare("SELECT u.role, CONCAT(COALESCE(e.first_name,''), ' ', COALESCE(e.last_name,'')) as full_name, u.username FROM users u LEFT JOIN employees e ON u.employee_id = e.employee_id WHERE u.user_id = ?");
        if ($u_stmt) {
            $u_stmt->bind_param("i", $reviewer_id);
            $u_stmt->execute();
            $u_row = $u_stmt->get_result()->fetch_assoc();
            $u_stmt->close();
            if ($u_row) {
                $editor_role = $u_row['role'] ?: 'HR Manager';
                $editor_name = trim($u_row['full_name']) ?: ($u_row['username'] ?: 'HR Manager');
            }
        }
    }
    
    $changes_json = !empty($formatted_changes) ? json_encode($formatted_changes, JSON_UNESCAPED_UNICODE) : null;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $step_num = 12;
    $step_title = 'Staff Edit Request (Approved)';
    $stmt_hist = $conn->prepare("INSERT INTO employee_edit_history (employee_id, edited_by, editor_name, editor_role, step_number, step_name, change_summary, changes_json, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    if ($stmt_hist) {
        $stmt_hist->bind_param("iississss", $eid, $reviewer_id, $editor_name, $editor_role, $step_num, $step_title, $summary, $changes_json, $ip);
        $stmt_hist->execute();
        $stmt_hist->close();
    }

    return true;
}

/**
 * Resolve the HRIS system role (users.role) that corresponds to a given job title string.
 * Maps HR job titles to HR Supervisor / HR Manager / HR Staff;
 * everything else maps to 'Employee' for branch-level non-HR positions.
 *
 * @param string $job_title
 * @return string  One of 'HR Manager', 'HR Supervisor', 'HR Staff', 'Employee'
 */
function resolveRoleFromJobTitle(string $job_title): string
{
    $t = strtolower(trim($job_title));
    if (str_contains($t, 'hr manager') || str_contains($t, 'human resources manager')) {
        return 'HR Manager';
    }
    if (str_contains($t, 'hr supervisor') || str_contains($t, 'human resources supervisor')) {
        return 'HR Supervisor';
    }
    if (str_contains($t, 'hr staff') || str_contains($t, 'human resources staff') || str_contains($t, 'hr ')) {
        // Catches 'HR Staff I', 'HR Staff on Probation', etc.
        if (str_starts_with($t, 'hr ') || str_starts_with($t, 'human resources ')) {
            return 'HR Staff';
        }
    }
    return 'Employee';
}

/**
 * Execute the full application of a career movement:
 * 1. Updates employees.job_title, job_title_id, department_id, rank_category_id, branch_id
 * 2. Updates users.role and users.branch_id (RBAC)
 * 3. Logs a ROLE_CHANGE audit log if role changed
 * 4. Sends in-app notification to employee
 * 5. Marks career_movements.is_applied = 1
 */
function executeCareerMovementApplication($conn, array $movement, int $movement_id): void
{
    if (!ensureCareerProgressionMovements($conn)) {
        throw new RuntimeException('Career movement history could not be initialized.');
    }
    ensureUserAccountSecuritySchema($conn);
    $eid          = (int)$movement['employee_id'];
    $new_position = trim((string)($movement['new_position'] ?? ''));
    $new_bid      = !empty($movement['new_branch_id']) ? (int)$movement['new_branch_id'] : null;

    $before_stmt = $conn->prepare("
        SELECT e.first_name, e.last_name, e.job_title, e.branch_id, e.department_id, e.rank_category_id,
               d.department_name, b.branch_name
        FROM employees e
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN branches b ON b.branch_id = e.branch_id
        WHERE e.employee_id = ? LIMIT 1
    ");
    $before_stmt->bind_param("i", $eid);
    $before_stmt->execute();
    $before = $before_stmt->get_result()->fetch_assoc() ?: [];
    $before_stmt->close();

    $transfer_cohorts = [];
    $pending_package_assignments = [];
    if (($movement['movement_type'] ?? '') === 'Transfer') {
        $transfer_cohorts = getEmployeeSharedBehaviorPackageCohorts($conn, $eid);
        $pending_package_assignments = getEmployeePendingPackageReviewAssignments($conn, $eid);
    }

    // ── 1. Update employee position/branch ───────────────────────────────────
    // Only update job_title if a new position was actually specified
    $has_new_position = $new_position !== '';

    if ($has_new_position) {
        // Lookup job_titles metadata (job_title_id, department_id, rank_category_id)
        $jt_stmt = $conn->prepare("SELECT job_title_id, department_id, rank_category_id FROM job_titles WHERE job_title = ? AND is_active = 1 LIMIT 1");
        $jt_stmt->bind_param("s", $new_position);
        $jt_stmt->execute();
        $jt_info = $jt_stmt->get_result()->fetch_assoc();
        $jt_stmt->close();

        if ($jt_info) {
            $j_id = (int)$jt_info['job_title_id'];
            $d_id = (int)$jt_info['department_id'];
            $r_id = (int)$jt_info['rank_category_id'];

            if ($new_bid) {
                $eu = $conn->prepare("UPDATE employees SET job_title=?, job_title_id=?, department_id=?, rank_category_id=?, branch_id=? WHERE employee_id=?");
                $eu->bind_param("siiiii", $new_position, $j_id, $d_id, $r_id, $new_bid, $eid);
            } else {
                $eu = $conn->prepare("UPDATE employees SET job_title=?, job_title_id=?, department_id=?, rank_category_id=? WHERE employee_id=?");
                $eu->bind_param("siiii", $new_position, $j_id, $d_id, $r_id, $eid);
            }
            $eu->execute(); $eu->close();
        } else {
            if ($new_bid) {
                $eu = $conn->prepare("UPDATE employees SET job_title=?, branch_id=? WHERE employee_id=?");
                $eu->bind_param("sii", $new_position, $new_bid, $eid);
            } else {
                $eu = $conn->prepare("UPDATE employees SET job_title=? WHERE employee_id=?");
                $eu->bind_param("si", $new_position, $eid);
            }
            $eu->execute(); $eu->close();
        }
    } elseif ($new_bid) {
        // No new position but branch is changing — only update branch_id
        $eu = $conn->prepare("UPDATE employees SET branch_id=? WHERE employee_id=?");
        $eu->bind_param("ii", $new_bid, $eid);
        $eu->execute(); $eu->close();
    }

    $after_stmt = $conn->prepare('SELECT d.department_name FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id WHERE e.employee_id = ? LIMIT 1');
    $after_stmt->bind_param('i', $eid);
    $after_stmt->execute();
    $after = $after_stmt->get_result()->fetch_assoc() ?: [];
    $after_stmt->close();
    $department_snapshot = $conn->prepare('UPDATE career_movements SET previous_department_name = ?, new_department_name = ? WHERE movement_id = ?');
    $previous_department = $before['department_name'] ?? null;
    $new_department = $after['department_name'] ?? null;
    $department_snapshot->bind_param('ssi', $previous_department, $new_department, $movement_id);
    $department_snapshot->execute();
    $department_snapshot->close();

    // ── 2. RBAC: Update users.role and users.branch_id ─────────────────────
    if (($movement['movement_type'] ?? '') === 'Transfer') {
        $department_stmt = $conn->prepare('SELECT department_id FROM employees WHERE employee_id = ? LIMIT 1');
        $department_stmt->bind_param('i', $eid);
        $department_stmt->execute();
        $current_department_id = (int) ($department_stmt->get_result()->fetch_assoc()['department_id'] ?? 0);
        $department_stmt->close();

        if ((int) ($before['department_id'] ?? 0) > 0
            && $current_department_id !== (int) ($before['department_id'] ?? 0)) {
            // Keep the active evaluation attached to its original package cohort,
            // then recalculate and move pending internal review assignments.
            recalculateSharedBehaviorCohorts($conn, $transfer_cohorts);
            reassignTransferredEmployeePackageReviews(
                $conn,
                $pending_package_assignments,
                $eid,
                (int) ($before['rank_category_id'] ?? 0)
            );
        }
    }

    $new_role = $has_new_position ? resolveRoleFromJobTitle($new_position) : null;

    $usr_stmt = $conn->prepare("
        SELECT user_id, role, branch_id
        FROM users
        WHERE employee_id = ? AND is_active = 1
        ORDER BY CASE WHEN role = 'Employee' THEN 1 ELSE 0 END, user_id
    ");
    $usr_stmt->bind_param("i", $eid);
    $usr_stmt->execute();
    $linked_users = $usr_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $usr_stmt->close();

    if (!empty($linked_users)) {
        $primary_hr_user = null;
        foreach ($linked_users as $candidate) {
            if (($candidate['role'] ?? '') !== 'Employee') {
                $primary_hr_user = $candidate;
                break;
            }
        }
        $primary_hr_user = $primary_hr_user ?: $linked_users[0];
        $old_role = $primary_hr_user['role'];
        if ($new_role === null) {
            $new_role = $old_role;
        }
        $hold_reason = 'Account held after approved career movement #' . $movement_id
            . '. An Admin must review the transition and issue new credentials.';

        $linked_uid = (int)$primary_hr_user['user_id'];
        $held_account_count = 0;
        $portal_account_count = 0;
        foreach ($linked_users as $linked_user) {
            $linked_account_id = (int)$linked_user['user_id'];
            // Former HR personnel keep Employee Portal access; only the HRIS account is held.
            $is_portal_account = (($linked_user['role'] ?? '') === 'Employee');
            // Keep the existing HRIS role on held records so HRIS and portal
            // credentials remain distinguishable after a movement.
            $account_role = $is_portal_account ? 'Employee' : $linked_user['role'];
            $new_user_bid = $new_bid ?? ($linked_user['branch_id'] !== null ? (int)$linked_user['branch_id'] : null);
            if ($is_portal_account) {
                $portal_account_count++;
                if ($new_user_bid !== null) {
                    $upd_user = $conn->prepare("UPDATE users SET role = ?, branch_id = ?, account_hold = 0, account_hold_reason = NULL, account_hold_at = NULL, account_hold_movement_id = NULL WHERE user_id = ?");
                    $upd_user->bind_param("sii", $account_role, $new_user_bid, $linked_account_id);
                } else {
                    $upd_user = $conn->prepare("UPDATE users SET role = ?, branch_id = NULL, account_hold = 0, account_hold_reason = NULL, account_hold_at = NULL, account_hold_movement_id = NULL WHERE user_id = ?");
                    $upd_user->bind_param("si", $account_role, $linked_account_id);
                }
            } elseif ($new_user_bid !== null) {
                $held_account_count++;
                $upd_user = $conn->prepare("UPDATE users SET role = ?, branch_id = ?, account_hold = 1, account_hold_reason = ?, account_hold_at = NOW(), account_hold_movement_id = ? WHERE user_id = ?");
                $upd_user->bind_param("sisii", $account_role, $new_user_bid, $hold_reason, $movement_id, $linked_account_id);
            } else {
                $held_account_count++;
                $upd_user = $conn->prepare("UPDATE users SET role = ?, branch_id = NULL, account_hold = 1, account_hold_reason = ?, account_hold_at = NOW(), account_hold_movement_id = ? WHERE user_id = ?");
                $upd_user->bind_param("ssii", $account_role, $hold_reason, $movement_id, $linked_account_id);
            }
            $upd_user->execute();
            $upd_user->close();
        }

        $after_stmt = $conn->prepare("
            SELECT e.job_title, d.department_name, b.branch_name
            FROM employees e
            LEFT JOIN departments d ON d.department_id = e.department_id
            LEFT JOIN branches b ON b.branch_id = e.branch_id
            WHERE e.employee_id = ? LIMIT 1
        ");
        $after_stmt->bind_param("i", $eid);
        $after_stmt->execute();
        $after = $after_stmt->get_result()->fetch_assoc() ?: [];
        $after_stmt->close();

        $name = trim(($movement['employee_name'] ?? '') ?: (($before['first_name'] ?? '') . ' ' . ($before['last_name'] ?? '')));
        $account_summary_parts = [];
        if ($held_account_count > 0) {
            $account_summary_parts[] = $held_account_count . ' HRIS account(s) held';
        }
        if ($portal_account_count > 0) {
            $account_summary_parts[] = $portal_account_count . ' Employee Portal account(s) kept active';
        }
        $account_summary = implode('; ', $account_summary_parts);
        $summary = "Employee: {$name} (ID {$eid}). "
            . "Position: " . ($before['job_title'] ?? '—') . " → " . ($after['job_title'] ?? $new_position ?: '—') . ". "
            . "Department: " . ($before['department_name'] ?? '—') . " → " . ($after['department_name'] ?? '—') . ". "
            . "Branch: " . ($before['branch_name'] ?? '—') . " → " . ($after['branch_name'] ?? '—') . ". "
            . "System role: {$old_role} → {$new_role}. "
            . "Effective date: " . ($movement['effective_date'] ?? '—') . ". "
            . "{$account_summary}. Historical records remain attached to employee ID {$eid}.";

        $admin_res = $conn->query("SELECT user_id FROM users WHERE role = 'Admin' AND is_active = 1 AND account_hold = 0");
        if ($admin_res) {
            while ($admin = $admin_res->fetch_assoc()) {
                createNotification(
                    $conn,
                    (int)$admin['user_id'],
                    'Account Hold Review Required',
                    $summary . ' Review the account and issue new credentials before reactivation.',
                    BASE_URL . '/admin/employee-accounts.php?search=' . urlencode($name)
                );
            }
        }

        // ── 3. Audit log for role change ───────────────────────────────────
        if ($old_role !== $new_role) {
            $audit_detail = "Role changed from '{$old_role}' to '{$new_role}' via Career Movement (ID: {$movement_id}) — {$movement['movement_type']} to '{$new_position}'";
            $al = $conn->prepare("INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, details) VALUES (?, 'ROLE_CHANGE', 'User', ?, ?)");
            $al->bind_param("iis", $linked_uid, $linked_uid, $audit_detail);
            $al->execute(); $al->close();

            // ── 4. In-app notification to the employee ─────────────────────
            $notif_title = 'Your Position & System Access Has Been Updated';
            $notif_msg   = "Congratulations! Your career movement ({$movement['movement_type']}) to '{$new_position}' has taken effect. Your system role has been updated to '{$new_role}'. Please re-login to apply your new access permissions.";
            $notif_link  = BASE_URL . '/employee/my-employment.php';
            createNotification($conn, $linked_uid, $notif_title, $notif_msg, $notif_link);
        }
        logAudit(
            $conn,
            $linked_uid,
            'ACCOUNT_HOLD',
            'User',
            $linked_uid,
            "Account placed on hold after career movement #{$movement_id}. {$summary}"
        );
    }

    // ── 5. Mark movement as applied ────────────────────────────────────────
    $mark = $conn->prepare("UPDATE career_movements SET is_applied = 1 WHERE movement_id = ?");
    $mark->bind_param("i", $movement_id);
    $mark->execute();
    $mark->close();
}

/**
 * Apply all due (Approved, is_applied=0, effective_date<=today) career movements.
 */
function applyDueCareerProgressionMovements($conn)
{
    if (!ensureCareerProgressionMovements($conn)) {
        return;
    }

    $today = date('Y-m-d');

    $stmt = $conn->prepare("
        SELECT cm.movement_id, cm.employee_id, cm.new_position, cm.new_branch_id,
               cm.movement_type,
               CONCAT(e.first_name,' ',e.last_name) AS employee_name
        FROM career_movements cm
        JOIN employees e ON cm.employee_id = e.employee_id
        WHERE cm.approval_status = 'Approved' AND cm.is_applied = 0 AND cm.effective_date <= ?
    ");
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($movement = $result->fetch_assoc()) {
        $movement_id = (int) $movement['movement_id'];
        executeCareerMovementApplication($conn, $movement, $movement_id);
    }

    $stmt->close();
}



/**

 * Display flash message if exists

 */

function renderFlashPopup($type, $message)
{

    $flash_icons = [

        'success' => 'fas fa-check-circle',

        'danger' => 'fas fa-exclamation-circle',

        'warning' => 'fas fa-exclamation-triangle',

        'info' => 'fas fa-info-circle',

        'primary' => 'fas fa-bell',

    ];

    $icon = $flash_icons[$type] ?? 'fas fa-bell';

    $flash_titles = [

        'success' => 'Success!',

        'danger' => 'Failed!',

        'warning' => 'Warning!',

        'info' => 'Notice!',

        'primary' => 'Notice!',

    ];

    $title = $flash_titles[$type] ?? 'Notice!';

    $allowed_types = ['success', 'danger', 'warning', 'info', 'primary'];
    $type_class = in_array($type, $allowed_types, true) ? $type : 'info';

    echo '<div class="flash-message-banner flash-message-' . e($type_class) . ' alert alert-dismissible fade show" role="alert">';
    echo '<div class="flash-message-icon"><i class="' . e($icon) . '"></i></div>';
    echo '<div class="flash-message-copy">';
    echo '<span class="flash-message-app">Raquel HRMS</span>';
    echo '<strong class="flash-message-title">' . e($title) . '</strong>';
    echo '<span class="flash-message-text">' . $message . '</span>';
    echo '</div>';
    echo '<button type="button" class="flash-message-close" aria-label="Close notification" title="Close">&times;</button>';
    echo '</div>';

}



function displayFlashMessage()
{

    if (isset($_SESSION['flash_message'])) {

        $type = $_SESSION['flash_type'] ?? 'info';

        $message = $_SESSION['flash_message'];

        unset($_SESSION['flash_type'], $_SESSION['flash_message']);

        renderFlashPopup($type, $message);

    }

}



/**

 * Get a single system setting by key

 */

function getSetting($conn, $key, $default = null)
{

    try {
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    } catch (mysqli_sql_exception $exception) {
        // Settings may be unavailable while a fresh schema is being imported.
        if ((int)$exception->getCode() === 1146) {
            return $default;
        }
        throw $exception;
    }
    if ($stmt === false) {
        if ($conn->errno === 1146) return $default;
        throw new mysqli_sql_exception($conn->error, $conn->errno);
    }

    $stmt->bind_param("s", $key);

    $stmt->execute();

    $res = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return $res ? $res['setting_value'] : $default;

}



/**

 * Update a system setting

 */

function updateSetting($conn, $key, $value)
{

    $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");

    $stmt->bind_param("sss", $key, $value, $value);

    $success = $stmt->execute();

    $stmt->close();

    return $success;

}

function passwordPolicyRules($conn)
{
    $minimum = max(6, min(32, (int)getSetting($conn, 'pwd_min_length', '8')));
    $rules = ["at least $minimum characters" => ".{" . $minimum . ",}"];
    foreach ([
        'pwd_require_upper' => ['an uppercase letter', '[A-Z]'],
        'pwd_require_number' => ['a number', '[0-9]'],
        'pwd_require_special' => ['a special character (#?!@$%^&*)', '[#?!@$%^&*]'],
    ] as $key => [$description, $pattern]) {
        if (getSetting($conn, $key, '1') === '1') {
            $rules[$description] = $pattern;
        }
    }
    return $rules;
}

function passwordPolicyError($password, $rules)
{
    $missing = [];
    foreach ($rules as $description => $pattern) {
        if (!preg_match('/' . $pattern . '/su', $password)) {
            $missing[] = $description;
        }
    }
    return $missing ? 'New password needs ' . implode(', ', $missing) . '.' : '';
}

// Serialize password checks for each account, including simultaneous submissions.
function checkEmployeePortalCredentials($conn, $username, $password, $exactUsername)
{
    $disabled = 'Your account has been disabled after repeated failed login attempts. Please contact the IT Department or your department head to request account reactivation and a password reset.';
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            SELECT u.user_id, u.employee_id, u.username, u.email, u.password_hash, u.archive_session_version, u.archive_reset_required, EXISTS(SELECT 1 FROM employee_archives a WHERE a.employee_id=u.employee_id) AS archived, u.portal_login_failures, TIMESTAMPDIFF(SECOND, NOW(), u.portal_locked_until) AS wait_seconds, u.full_name, u.role, u.branch_id, u.is_active, u.account_hold, u.first_login_completed, u.must_change_password, e.is_active as emp_is_active, e.employment_status
            FROM users u
            LEFT JOIN employees e ON u.employee_id = e.employee_id
            WHERE BINARY u.username = ?
              AND u.employee_id IS NOT NULL
              AND u.role IN ('Employee', 'President and CEO')
            LIMIT 1 FOR UPDATE
        ");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $error = '';
        if (!$user) {
            $error = 'Invalid credentials.';
        } elseif ($user['archived'] || $user['archive_reset_required']) {
            $error = 'Portal access is blocked. Contact your administrator.';
        } elseif ((int)$user['portal_login_failures'] >= 9) {
            $error = $disabled;
        } elseif (!$user['is_active'] || (string)$user['emp_is_active'] === '0' || strcasecmp($user['employment_status'] ?? '', 'Inactive') === 0) {
            $error = 'Your account has been deactivated.';
        } elseif ($user['account_hold']) {
            $error = 'Your account is on hold after an employee movement. Please contact an administrator for new credentials.';
        } elseif ($user['role'] !== 'Employee') {
            if (!$exactUsername || !password_verify($password, $user['password_hash'])) {
                $error = 'Invalid credentials.';
            }
        } elseif ($user['wait_seconds'] > 0) {
            $error = "Too many failed login attempts. Please try again in {$user['wait_seconds']} seconds.  ";
        } else {
            $valid = $exactUsername && password_verify($password, $user['password_hash']);
            $failures = $valid ? 0 : (int)$user['portal_login_failures'] + 1;
            $seconds = [3 => 60, 6 => 180][$failures] ?? 0; //dito po
            if ($failures || $user['portal_login_failures']) {
                $update = $conn->prepare("UPDATE users SET portal_login_failures=?, portal_locked_until=IF(? > 0, DATE_ADD(NOW(), INTERVAL ? SECOND), NULL), is_active=IF(? >= 9, 0, is_active) WHERE user_id=?");
                $update->bind_param('iiiii', $failures, $seconds, $seconds, $failures, $user['user_id']);
                $update->execute();
            }
            if (!$valid) {
                $error = $failures >= 9 ? $disabled : 'Invalid credentials.';
                if ($seconds) {
                    $error = 'Too many failed login attempts. Please try again in ' . ($seconds === 60 ? '1 minute.' : '3 minutes.');
                }
            }
        }
        $conn->commit();
        return [$user, $error];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**

 * Check if the login attempt should be blocked due to brute force

 */

function checkLoginBruteForce($conn, $identifier, $ip)
{
    $lockout_time = 30; // seconds
    $max_attempts = 5;
    $max_ip_attempts = 10;

    $remaining_identifier = 0;
    $remaining_ip = 0;

    // Check by Identifier (Username/Email)
    $stmt = $conn->prepare("
        SELECT 
            COUNT(*) as attempt_count,
            TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MAX(attempt_time), INTERVAL ? SECOND)) as remaining
        FROM login_attempts
        WHERE identifier = ? AND attempt_time > DATE_SUB(NOW(), INTERVAL ? SECOND)
    ");
    $stmt->bind_param("isi", $lockout_time, $identifier, $lockout_time);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    if ($result && (int)$result['attempt_count'] >= $max_attempts) {
        $remaining_identifier = max(0, (int)$result['remaining']);
    }
    $stmt->close();

    // Check by IP
    $stmt = $conn->prepare("
        SELECT 
            COUNT(*) as attempt_count,
            TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MAX(attempt_time), INTERVAL ? SECOND)) as remaining
        FROM login_attempts
        WHERE ip_address = ? AND attempt_time > DATE_SUB(NOW(), INTERVAL ? SECOND)
    ");
    $stmt->bind_param("isi", $lockout_time, $ip, $lockout_time);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    if ($result && (int)$result['attempt_count'] >= $max_ip_attempts) {
        $remaining_ip = max(0, (int)$result['remaining']);
    }
    $stmt->close();

    return max($remaining_identifier, $remaining_ip);
}



/**

 * Register a failed login attempt

 */

function registerLoginAttempt($conn, $identifier, $ip)
{

    $stmt = $conn->prepare("INSERT INTO login_attempts (identifier, ip_address) VALUES (?, ?)");

    $stmt->bind_param("ss", $identifier, $ip);

    $stmt->execute();

    $stmt->close();

}



/**

 * Clear login attempts for a successful login

 */

function clearLoginAttempts($conn, $identifier, $ip)
{

    $stmt = $conn->prepare("DELETE FROM login_attempts WHERE identifier = ? OR ip_address = ?");

    $stmt->bind_param("ss", $identifier, $ip);

    $stmt->execute();

    $stmt->close();

}



/**

 * Ensure employees table has reports_to column for supervisor-subordinate relationships

 */

function ensureEmployeesReportsTo($conn)
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $result = $conn->query("SHOW COLUMNS FROM employees LIKE 'reports_to'");
        if ($result) {
            if ($result->num_rows === 0) {
                $conn->query("ALTER TABLE employees ADD COLUMN reports_to INT NULL AFTER branch_id, ADD CONSTRAINT fk_employees_reports_to FOREIGN KEY (reports_to) REFERENCES employees(employee_id) ON DELETE SET NULL");
            }
            $result->free();
        }
    } catch (mysqli_sql_exception $e) {
        return false;
    }
    $ensured = true;
    return true;
}



/**

 * Get all subordinates (employees who report to the given employee_id)

 */

function getEmployeeSubordinates($conn, $supervisor_employee_id)
{

    ensureEmployeesReportsTo($conn);

    $supervisor_employee_id = (int) $supervisor_employee_id;

    $subordinates = [];

    $department_stmt = $conn->prepare("
        SELECT d.department_name
        FROM employees e
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE e.employee_id = ?
        LIMIT 1
    ");
    $department_stmt->bind_param("i", $supervisor_employee_id);
    $department_stmt->execute();
    $department_name = $department_stmt->get_result()->fetch_assoc()['department_name'] ?? '';
    $department_stmt->close();

    if ($department_name === 'Human Resources') {
        $stmt = $conn->prepare("
            SELECT e.employee_id, e.employee_code, e.first_name, e.last_name, e.job_title, e.branch_id
            FROM employees e
            JOIN departments d ON d.department_id = e.department_id AND d.is_active = 1
            WHERE d.department_name = 'Human Resources'
              AND e.is_active = 1
              AND e.deleted_at IS NULL
            ORDER BY e.last_name, e.first_name
        ");
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $reporting_line = getHRDirectReportByPosition($conn, (int)$row['employee_id']);
            if ($reporting_line['is_hr_employee']
                && $reporting_line['supervisor']
                && (int)$reporting_line['supervisor']['supervisor_employee_id'] === $supervisor_employee_id) {
                $subordinates[] = $row;
            }
        }

        $stmt->close();
        return $subordinates;
    }



    $stmt = $conn->prepare("

        SELECT employee_id, employee_code, first_name, last_name, job_title, branch_id

        FROM employees

        WHERE reports_to = ? AND is_active = 1

        ORDER BY last_name, first_name

    ");

    $stmt->bind_param("i", $supervisor_employee_id);

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {

        $subordinates[] = $row;

    }

    $stmt->close();



    return $subordinates;

}



/**

 * Check if an employee has subordinates (is a supervisor)

 */

function hasEmployeeSubordinates($conn, $employee_id)
{

    ensureEmployeesReportsTo($conn);

    $employee_id = (int) $employee_id;

    $department_stmt = $conn->prepare("
        SELECT d.department_name
        FROM employees e
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE e.employee_id = ?
        LIMIT 1
    ");
    $department_stmt->bind_param("i", $employee_id);
    $department_stmt->execute();
    $department_name = $department_stmt->get_result()->fetch_assoc()['department_name'] ?? '';
    $department_stmt->close();

    if ($department_name === 'Human Resources') {
        return count(getEmployeeSubordinates($conn, $employee_id)) > 0;
    }



    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM employees WHERE reports_to = ? AND is_active = 1");

    $stmt->bind_param("i", $employee_id);

    $stmt->execute();

    $count = (int) ($stmt->get_result()->fetch_assoc()['count'] ?? 0);

    $stmt->close();



    return $count > 0;

}



/**
 * Check if a branch has no active Manager or Supervisor.
 * Used to determine whether HR Staff must initiate career movement
 * requests on behalf of that branch (leaderless branch scenario).
 *
 * @param  mysqli $conn
 * @param  int    $branch_id
 * @return bool   true = leaderless (no Manager/Supervisor found)
 */
function isBranchLeaderless($conn, $branch_id)
{
    $branch_id = (int) $branch_id;
    if ($branch_id <= 0) {
        return true; // no branch assigned → treat as leaderless
    }

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM employees
        WHERE branch_id = ?
          AND is_active  = 1
          AND deleted_at IS NULL
          AND (
                job_title LIKE '%Manager%'
             OR job_title LIKE '%Supervisor%'
          )
    ");
    $stmt->bind_param("i", $branch_id);
    $stmt->execute();
    $cnt = (int) ($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $stmt->close();

    return $cnt === 0; // true = leaderless
}



/**
 * Check if an employee has supervisor privileges.
 * Returns true if the employee:
 *   (1) has at least one active subordinate (reports_to rows), OR
 *   (2) holds a supervisor/manager job title or rank category (rank_category_id 3 or 4).
 * This allows Branch Supervisors and Branch Managers to access supervisor features
 * even when reports_to relationships have not been fully set up in the database.
 */
function hasSupervisorPrivileges($conn, $employee_id)
{
    $employee_id = (int) $employee_id;
    if (!$employee_id) {
        return false;
    }

    // Check 1: Has at least one direct subordinate
    if (hasEmployeeSubordinates($conn, $employee_id)) {
        return true;
    }

    // Check 2: Holds a supervisor or manager job title / rank category
    $stmt = $conn->prepare("
        SELECT employee_id
        FROM employees
        WHERE employee_id = ?
          AND is_active = 1
          AND (
              rank_category_id IN (3, 4)
              OR job_title LIKE '%Supervisor%'
              OR job_title LIKE '%Manager%'
          )
        LIMIT 1
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $res !== null;
}



/**

 * Get employee name by ID

 */

function getEmployeeNameById($conn, $employee_id)
{

    $employee_id = (int) $employee_id;

    $stmt = $conn->prepare("SELECT CONCAT(first_name, ' ', last_name) as full_name FROM employees WHERE employee_id = ? LIMIT 1");

    $stmt->bind_param("i", $employee_id);

    $stmt->execute();

    $result = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return $result ? $result['full_name'] : 'Unknown';

}



/**

 * Get columns for evaluations table

 */

function getEvaluationsTableColumns($conn)
{
    $columns = [];
    try {
        $result = $conn->query("SHOW COLUMNS FROM evaluations");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $columns[$row['Field']] = true;
            }
            $result->free();
        }
    } catch (mysqli_sql_exception $e) {
        return [];
    }
    return $columns;
}

function getTableColumns($conn, $table_name)
{
    $columns = [];
    $safe_table = preg_replace('/[^A-Za-z0-9_]/', '', $table_name);
    if ($safe_table === '') {
        return $columns;
    }

    try {
        $result = $conn->query("SHOW COLUMNS FROM `{$safe_table}`");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $columns[$row['Field']] = true;
            }
            $result->free();
        }
    } catch (mysqli_sql_exception $e) {
        return [];
    }

    return $columns;
}



function getEvaluationCriteriaTableColumns($conn)
{
    $columns = [];
    try {
        $result = $conn->query("SHOW COLUMNS FROM evaluation_criteria");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $columns[$row['Field']] = true;
            }
            $result->free();
        }
    } catch (mysqli_sql_exception $e) {
        return [];
    }
    return $columns;
}



function evaluationsStatusSupports($conn, $required_statuses)
{
    try {
        $result = $conn->query("SHOW COLUMNS FROM evaluations LIKE 'status'");
        $status_column = $result ? $result->fetch_assoc() : null;
        if ($result) {
            $result->free();
        }
        $column_type = (string) ($status_column['Type'] ?? '');

        if ($column_type === '') {
            return false;
        }

        foreach ($required_statuses as $status) {
            if (strpos($column_type, "'" . $status . "'") === false) {
                return false;
            }
        }

        return true;
    } catch (mysqli_sql_exception $e) {
        return false;
    }
}



function ensureHistoricalImportSchema($conn)
{
    try {
        $columns = getEvaluationsTableColumns($conn);
        $historical_columns = [
            'is_historical' => "ALTER TABLE evaluations ADD COLUMN is_historical TINYINT(1) NOT NULL DEFAULT 0 AFTER deleted_at",
            'record_source' => "ALTER TABLE evaluations ADD COLUMN record_source VARCHAR(40) NOT NULL DEFAULT 'System Workflow' AFTER is_historical",
            'import_batch_id' => "ALTER TABLE evaluations ADD COLUMN import_batch_id INT NULL AFTER record_source",
            'legacy_reference' => "ALTER TABLE evaluations ADD COLUMN legacy_reference VARCHAR(150) NULL AFTER import_batch_id",
            'historical_remarks' => "ALTER TABLE evaluations ADD COLUMN historical_remarks TEXT NULL AFTER legacy_reference",
        ];

        foreach ($historical_columns as $column => $sql) {
            if (!isset($columns[$column])) {
                $conn->query($sql);
            }
        }
        if (!evaluationsStatusSupports($conn, ['Imported'])) {
            $conn->query("ALTER TABLE evaluations MODIFY COLUMN status ENUM('Draft','Pending Self-Rating','Pending Reporting Review','Pending Dept Supervisor','Pending Dept Manager','Pending Supervisor','Pending HR Consolidation','Pending Team Consolidation','Pending Manager','Supervisor Confirmed','Approved','Imported','Rejected','Returned') DEFAULT 'Draft'");
        }

        $batch_columns = getTableColumns($conn, 'evaluation_import_batches');
        if (!isset($batch_columns['import_batch_id'])) {
            $conn->query("CREATE TABLE IF NOT EXISTS evaluation_import_batches (
                import_batch_id INT AUTO_INCREMENT PRIMARY KEY,
                uploaded_filename VARCHAR(255) NOT NULL,
                import_mode ENUM('Summary','Detailed') NOT NULL,
                imported_by INT NOT NULL,
                imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                total_rows INT NOT NULL DEFAULT 0,
                successful_rows INT NOT NULL DEFAULT 0,
                failed_rows INT NOT NULL DEFAULT 0,
                status ENUM('Preview','Imported','Cancelled','Rolled Back') NOT NULL DEFAULT 'Preview',
                error_log LONGTEXT NULL,
                INDEX idx_import_batch_user (imported_by),
                INDEX idx_import_batch_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        $error_columns = getTableColumns($conn, 'evaluation_import_errors');
        if (!isset($error_columns['error_id'])) {
            $conn->query("CREATE TABLE IF NOT EXISTS evaluation_import_errors (
                error_id INT AUTO_INCREMENT PRIMARY KEY,
                import_batch_id INT NOT NULL,
                row_number INT NOT NULL,
                employee_code VARCHAR(50) NULL,
                error_message TEXT NOT NULL,
                raw_data LONGTEXT NULL,
                INDEX idx_import_error_batch (import_batch_id),
                CONSTRAINT fk_import_error_batch FOREIGN KEY (import_batch_id) REFERENCES evaluation_import_batches(import_batch_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        $existing_columns = getTableColumns($conn, 'evaluations');
        if (isset($existing_columns['is_historical']) && !isset($existing_columns['record_source'])) {
            $conn->query("ALTER TABLE evaluations ADD COLUMN record_source VARCHAR(40) NOT NULL DEFAULT 'System Workflow' AFTER is_historical");
        }

        return true;
    } catch (mysqli_sql_exception $e) {
        return false;
    }
}

function ensureEvaluationWorkflowSchema($conn)
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $columns = getEvaluationsTableColumns($conn);

        $optional_columns = [

            'assigned_by' => "ALTER TABLE evaluations ADD COLUMN assigned_by INT NULL AFTER submitted_by",

            'assigned_at' => "ALTER TABLE evaluations ADD COLUMN assigned_at DATETIME NULL AFTER assigned_by",

            'supervisor_confirmed_by' => "ALTER TABLE evaluations ADD COLUMN supervisor_confirmed_by INT NULL AFTER approved_by",

            'supervisor_confirmed_date' => "ALTER TABLE evaluations ADD COLUMN supervisor_confirmed_date DATETIME NULL AFTER supervisor_confirmed_by",

            'supervisor_altered_scores' => "ALTER TABLE evaluations ADD COLUMN supervisor_altered_scores TINYINT(1) DEFAULT 0 AFTER supervisor_confirmed_date",

            'sent_to_hr_date' => "ALTER TABLE evaluations ADD COLUMN sent_to_hr_date DATETIME NULL AFTER supervisor_altered_scores",

            'sent_to_hr_by' => "ALTER TABLE evaluations ADD COLUMN sent_to_hr_by INT NULL AFTER sent_to_hr_date",

            'supervisor_rating' => "ALTER TABLE evaluations ADD COLUMN supervisor_rating DECIMAL(5,2) NULL AFTER supervisor_comments",

            'manager_rating' => "ALTER TABLE evaluations ADD COLUMN manager_rating DECIMAL(5,2) NULL AFTER manager_comments",

            'dept_supervisor_confirmed_by' => "ALTER TABLE evaluations ADD COLUMN dept_supervisor_confirmed_by INT NULL AFTER supervisor_confirmed_date",

            'dept_supervisor_confirmed_date' => "ALTER TABLE evaluations ADD COLUMN dept_supervisor_confirmed_date DATETIME NULL AFTER dept_supervisor_confirmed_by",

            'dept_manager_endorsed_by' => "ALTER TABLE evaluations ADD COLUMN dept_manager_endorsed_by INT NULL AFTER dept_supervisor_confirmed_date",

            'dept_manager_endorsed_date' => "ALTER TABLE evaluations ADD COLUMN dept_manager_endorsed_date DATETIME NULL AFTER dept_manager_endorsed_by",

            'dept_manager_comments' => "ALTER TABLE evaluations ADD COLUMN dept_manager_comments TEXT NULL AFTER supervisor_comments",

            'supervisor_lock_user_id' => "ALTER TABLE evaluations ADD COLUMN supervisor_lock_user_id INT NULL AFTER dept_manager_endorsed_date",

            'supervisor_lock_expires' => "ALTER TABLE evaluations ADD COLUMN supervisor_lock_expires DATETIME NULL AFTER supervisor_lock_user_id",

            'manager_lock_user_id' => "ALTER TABLE evaluations ADD COLUMN manager_lock_user_id INT NULL AFTER supervisor_lock_expires",

            'manager_lock_expires' => "ALTER TABLE evaluations ADD COLUMN manager_lock_expires DATETIME NULL AFTER manager_lock_user_id",

            'employee_consent_agreed' => "ALTER TABLE evaluations ADD COLUMN employee_consent_agreed TINYINT(1) DEFAULT 0 AFTER staff_comments",

            'employee_signature_data' => "ALTER TABLE evaluations ADD COLUMN employee_signature_data LONGTEXT NULL AFTER employee_consent_agreed",

            'employee_signed_at' => "ALTER TABLE evaluations ADD COLUMN employee_signed_at DATETIME NULL AFTER employee_signature_data",

        ];



        foreach ($optional_columns as $column => $sql) {

            if (!isset($columns[$column])) {

                $conn->query($sql);

            }

        }



        $required_statuses = [
            'Draft',
            'Pending Self-Rating',
            'Pending Reporting Review',
            'Pending Dept Supervisor',
            'Pending Dept Manager',
            'Pending Supervisor',
            'Pending HR Consolidation',
            'Pending Team Consolidation',
            'Pending Manager',
            'Supervisor Confirmed',
            'Approved',
            'Imported',
            'Rejected',
            'Returned'
        ];

        if (!evaluationsStatusSupports($conn, $required_statuses)) {
            $conn->query("
                ALTER TABLE evaluations
                MODIFY COLUMN status ENUM(
                    'Draft',
                    'Pending Self-Rating',
                    'Pending Reporting Review',
                    'Pending Dept Supervisor',
                    'Pending Dept Manager',
                    'Pending Supervisor',
                    'Pending HR Consolidation',
                    'Pending Team Consolidation',
                    'Pending Manager',
                    'Supervisor Confirmed',
                    'Approved',
                    'Imported',
                    'Rejected',
                    'Returned'
                ) DEFAULT 'Draft'
            ");
        }

        $criteria_columns = getEvaluationCriteriaTableColumns($conn);

        if (!isset($criteria_columns['is_custom'])) {
            $conn->query("ALTER TABLE evaluation_criteria ADD COLUMN is_custom TINYINT(1) DEFAULT 0 AFTER sort_order");
        }

        $score_columns = [];
        $score_cols_result = $conn->query('SHOW COLUMNS FROM evaluation_scores');
        if ($score_cols_result) {
            while ($score_col = $score_cols_result->fetch_assoc()) {
                $score_columns[$score_col['Field']] = true;
            }
            $score_cols_result->free();
        }

        $score_optional_columns = [
            'supervisor_override_score' => "ALTER TABLE evaluation_scores ADD COLUMN supervisor_override_score DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'Score overridden by HR Supervisor' AFTER weighted_score",
            'supervisor_override_by' => "ALTER TABLE evaluation_scores ADD COLUMN supervisor_override_by INT NULL DEFAULT NULL COMMENT 'User ID of HR Supervisor who overrode' AFTER supervisor_override_score",
            'supervisor_override_at' => "ALTER TABLE evaluation_scores ADD COLUMN supervisor_override_at DATETIME NULL DEFAULT NULL COMMENT 'When override was made' AFTER supervisor_override_by",
            'manager_override_score' => "ALTER TABLE evaluation_scores ADD COLUMN manager_override_score DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'Score overridden by HR Manager' AFTER supervisor_override_at",
            'manager_override_by' => "ALTER TABLE evaluation_scores ADD COLUMN manager_override_by INT NULL DEFAULT NULL COMMENT 'User ID of HR Manager who overrode' AFTER manager_override_score",
            'manager_override_at' => "ALTER TABLE evaluation_scores ADD COLUMN manager_override_at DATETIME NULL DEFAULT NULL COMMENT 'When manager override was made' AFTER manager_override_by",
            // Dept Manager override columns (recorded before HR Supervisor/Manager steps)
            'dept_manager_override_score' => "ALTER TABLE evaluation_scores ADD COLUMN dept_manager_override_score DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'Score adjusted by Department Manager' AFTER manager_override_at",
            'dept_manager_override_by' => "ALTER TABLE evaluation_scores ADD COLUMN dept_manager_override_by INT NULL DEFAULT NULL COMMENT 'User ID of Department Manager who adjusted' AFTER dept_manager_override_score",
            'dept_manager_override_at' => "ALTER TABLE evaluation_scores ADD COLUMN dept_manager_override_at DATETIME NULL DEFAULT NULL COMMENT 'When Department Manager adjustment was made' AFTER dept_manager_override_by",
        ];

        foreach ($score_optional_columns as $column => $sql) {
            if (!isset($score_columns[$column])) {
                $conn->query($sql);
            }
        }

        $conn->query("
            UPDATE notifications
            SET link = REPLACE(link, '/staff/my-submissions.php', '/staff/evaluation-history.php')
            WHERE link LIKE '%/staff/my-submissions.php%'
        ");

        ensureHistoricalImportSchema($conn);

        return true;

    } catch (mysqli_sql_exception $e) {

        return false;

    }

}



/**

 * Ensure evaluations table has 360-degree workflow columns

 */

function ensure360DegreeEvaluationColumns($conn)
{

    return ensureEvaluationWorkflowSchema($conn);

}

/**
 * Schema and helpers for the organization-driven, team-consolidated workflow.
 * This is deliberately separate from the legacy individual workflow so existing
 * evaluations remain readable while departments are migrated progressively.
 */
function ensureOrganizationEvaluationPackageSchema($conn)
{
    static $ensured = false;
    if ($ensured) return true;

    ensureEvaluationWorkflowSchema($conn);
    if (!ensureProbationaryEvaluationSchema($conn)) return false;
    if (!ensureHierarchicalEvaluationSchema($conn)) return false;

    try {
        $conn->query("CREATE TABLE IF NOT EXISTS evaluation_governance_approvers (
            governance_approver_id INT AUTO_INCREMENT PRIMARY KEY,
            governance_type ENUM('Board of Directors','Audit Committee','President','Division VP') NOT NULL,
            department_id INT NULL,
            employee_id INT NULL,
            user_id INT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_governance_employee (governance_type, department_id, employee_id),
            CONSTRAINT fk_governance_department FOREIGN KEY (department_id) REFERENCES departments(department_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Migrate existing installs: add department_id, employee_id and make user_id nullable.
        try {
            $conn->query("ALTER TABLE evaluation_governance_approvers
                ADD COLUMN IF NOT EXISTS department_id INT NULL AFTER governance_type,
                ADD COLUMN IF NOT EXISTS employee_id INT NULL AFTER department_id,
                MODIFY user_id INT NULL,
                MODIFY governance_type ENUM('Board of Directors','Audit Committee','President','Division VP') NOT NULL");
        } catch (mysqli_sql_exception $e) { /* Already migrated or unsupported — safe to ignore. */ }
        try {
            $conn->query("ALTER TABLE evaluation_governance_approvers ADD CONSTRAINT fk_governance_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE");
        } catch (mysqli_sql_exception $e) { /* Key already updated. */ }
        try {
            $conn->query("ALTER TABLE evaluation_governance_approvers ADD UNIQUE KEY uq_governance_employee (governance_type, department_id, employee_id)");
        } catch (mysqli_sql_exception $e) { /* Key already updated. */ }
        $conn->query("CREATE TABLE IF NOT EXISTS evaluation_packages (
            package_id INT AUTO_INCREMENT PRIMARY KEY,
            department_id INT NOT NULL,
            template_id INT NOT NULL,
            evaluation_type ENUM('Initial','Final','Quarterly','Annual') NOT NULL DEFAULT 'Annual',
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            consolidator_employee_id INT NULL,
            shared_behavior_score DECIMAL(5,2) NULL,
            current_step_order INT NULL,
            status ENUM('Pending Self-Ratings','Pending Consolidation','Pending Review','Pending Audit Approval','Pending Board Approval','Approved and Applied','Returned','Cancelled') NOT NULL DEFAULT 'Pending Self-Ratings',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_package_dept (department_id),
            INDEX idx_package_status (status, current_step_order),
            CONSTRAINT fk_package_department FOREIGN KEY (department_id) REFERENCES departments(department_id),
            CONSTRAINT fk_package_template FOREIGN KEY (template_id) REFERENCES evaluation_templates(template_id),
            CONSTRAINT fk_package_consolidator FOREIGN KEY (consolidator_employee_id) REFERENCES employees(employee_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Existing installs may predate Pending Audit Approval.
        try {
            $conn->query("ALTER TABLE evaluation_packages MODIFY status ENUM('Pending Self-Ratings','Pending Consolidation','Pending Review','Pending Audit Approval','Pending Board Approval','Approved and Applied','Returned','Cancelled') NOT NULL DEFAULT 'Pending Self-Ratings'");
        } catch (mysqli_sql_exception $e) {
            // Ignore when the column is already aligned or the table is unavailable.
        }

        $conn->query("CREATE TABLE IF NOT EXISTS evaluation_package_members (
            package_id INT NOT NULL,
            evaluation_id INT NOT NULL,
            PRIMARY KEY (package_id, evaluation_id),
            CONSTRAINT fk_package_member_package FOREIGN KEY (package_id) REFERENCES evaluation_packages(package_id) ON DELETE CASCADE,
            CONSTRAINT fk_package_member_evaluation FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("CREATE TABLE IF NOT EXISTS evaluation_package_route_steps (
            package_route_step_id INT AUTO_INCREMENT PRIMARY KEY,
            package_id INT NOT NULL,
            step_order INT NOT NULL,
            reviewer_employee_id INT NULL,
            reviewer_user_id INT NULL,
            step_label VARCHAR(160) NOT NULL,
            step_type ENUM('Consolidation','Review','Governance') NOT NULL DEFAULT 'Review',
            eligible_role VARCHAR(50) NULL,
            eligible_rank_category_id INT NULL,
            action_status ENUM('Waiting','Pending','Approved','Returned','Skipped') NOT NULL DEFAULT 'Waiting',
            claimed_at DATETIME NULL,
            acted_at DATETIME NULL,
            comments TEXT NULL,
            UNIQUE KEY uq_package_route_step (package_id, step_order),
            INDEX idx_route_reviewer (reviewer_user_id, action_status),
            CONSTRAINT fk_route_package FOREIGN KEY (package_id) REFERENCES evaluation_packages(package_id) ON DELETE CASCADE,
            CONSTRAINT fk_route_employee FOREIGN KEY (reviewer_employee_id) REFERENCES employees(employee_id) ON DELETE SET NULL,
            CONSTRAINT fk_route_user FOREIGN KEY (reviewer_user_id) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        try {
            $conn->query("ALTER TABLE evaluation_package_route_steps
                ADD COLUMN IF NOT EXISTS eligible_role VARCHAR(50) NULL AFTER step_type,
                ADD COLUMN IF NOT EXISTS eligible_rank_category_id INT NULL AFTER eligible_role,
                ADD COLUMN IF NOT EXISTS claimed_at DATETIME NULL AFTER action_status");
        } catch (mysqli_sql_exception $e) { /* Already migrated or unsupported — safe to ignore. */ }
        $conn->query("CREATE TABLE IF NOT EXISTS evaluation_package_audit (
            package_audit_id INT AUTO_INCREMENT PRIMARY KEY,
            package_id INT NOT NULL,
            user_id INT NULL,
            action VARCHAR(80) NOT NULL,
            remarks TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_package_audit (package_id, created_at),
            CONSTRAINT fk_package_audit_package FOREIGN KEY (package_id) REFERENCES evaluation_packages(package_id) ON DELETE CASCADE,
            CONSTRAINT fk_package_audit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Member status and joined_at_step columns for late-joining tracking.
        try {
            $conn->query("ALTER TABLE evaluation_package_members
                ADD COLUMN IF NOT EXISTS member_status ENUM('Normal','Late Rejoined','Pending Supervisor Catchup','Pending HR Catchup','Catchup Endorsed','Catchup Complete') NOT NULL DEFAULT 'Normal',
                ADD COLUMN IF NOT EXISTS joined_at_step INT NULL COMMENT 'Package step_order when this member joined (NULL = normal, joined at Step 1 or before)'");
        } catch (mysqli_sql_exception $e) {
            // Column already exists or table unavailable — ignore silently.
        }
        try {
            $conn->query("ALTER TABLE evaluation_package_members
                MODIFY member_status ENUM('Normal','Late Rejoined','Pending Supervisor Catchup','Pending HR Catchup','Catchup Endorsed','Catchup Complete') NOT NULL DEFAULT 'Normal'");
        } catch (mysqli_sql_exception $e) {
            // Safe to ignore if already altered
        }
        // Convert open HR department Supervisor/Manager steps to role-based,
        // unclaimed stages. Historical completed steps remain unchanged.
        $conn->query("UPDATE evaluation_package_route_steps rs
            JOIN evaluation_packages ep ON ep.package_id = rs.package_id
            JOIN departments d ON d.department_id = ep.department_id
            SET rs.eligible_role = CASE WHEN rs.step_order = 1 THEN 'HR Supervisor' ELSE 'HR Manager' END,
                rs.reviewer_employee_id = NULL,
                rs.reviewer_user_id = NULL,
                rs.claimed_at = NULL
            WHERE d.department_name = 'Human Resources'
              AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
              AND rs.step_order IN (1, 2)
              AND rs.step_type <> 'Governance'
              AND rs.action_status IN ('Pending', 'Waiting')
              AND rs.eligible_role IS NULL
              AND rs.reviewer_user_id IS NULL AND rs.reviewer_employee_id IS NULL");
        $conn->query("UPDATE evaluation_packages ep
            JOIN departments d ON d.department_id = ep.department_id
            JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
                AND rs.step_order = 1 AND rs.eligible_role = 'HR Supervisor'
            SET ep.consolidator_employee_id = NULL
            WHERE d.department_name = 'Human Resources'
              AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
              AND rs.action_status IN ('Pending', 'Waiting')
              AND rs.claimed_at IS NULL");
        // Convert open non-HR department steps to Employee Portal rank groups.
        // The employee account role is generic ('Employee'), so supervisor and
        // manager eligibility is determined by rank category within the package department.
        $conn->query("UPDATE evaluation_package_route_steps rs
            JOIN evaluation_packages ep ON ep.package_id = rs.package_id
            JOIN departments d ON d.department_id = ep.department_id
            SET rs.eligible_rank_category_id = CASE
                    WHEN rs.step_order = 1 AND EXISTS (
                        SELECT 1 FROM employees reviewer
                        JOIN users reviewer_user ON reviewer_user.employee_id = reviewer.employee_id
                            AND reviewer_user.role = 'Employee' AND reviewer_user.is_active = 1
                            AND COALESCE(reviewer_user.account_hold, 0) = 0
                        WHERE reviewer.department_id = ep.department_id
                          AND reviewer.rank_category_id = 4
                          AND reviewer.is_active = 1 AND reviewer.deleted_at IS NULL
                    ) THEN 4
                    WHEN rs.step_order = 1 THEN 3
                    ELSE 3
                END,
                rs.reviewer_employee_id = NULL,
                rs.reviewer_user_id = NULL,
                rs.claimed_at = NULL
            WHERE d.department_name <> 'Human Resources'
              AND ep.evaluation_type NOT IN ('Initial', 'Final')
              AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
              AND rs.step_order IN (1, 2)
              AND rs.step_type <> 'Governance'
              AND rs.action_status IN ('Pending', 'Waiting')
              AND rs.eligible_role IS NULL
              AND rs.eligible_rank_category_id IS NULL
              AND EXISTS (
                  SELECT 1 FROM employees available_reviewer
                  JOIN users available_user ON available_user.employee_id = available_reviewer.employee_id
                      AND available_user.role = 'Employee' AND available_user.is_active = 1
                      AND COALESCE(available_user.account_hold, 0) = 0
                  WHERE available_reviewer.department_id = ep.department_id
                    AND available_reviewer.rank_category_id IN (3, 4)
                    AND available_reviewer.is_active = 1 AND available_reviewer.deleted_at IS NULL
              )
              AND (rs.step_order = 1 OR EXISTS (
                  SELECT 1 FROM employees available_manager
                  JOIN users available_manager_user ON available_manager_user.employee_id = available_manager.employee_id
                      AND available_manager_user.role = 'Employee' AND available_manager_user.is_active = 1
                      AND COALESCE(available_manager_user.account_hold, 0) = 0
                  WHERE available_manager.department_id = ep.department_id
                    AND available_manager.rank_category_id = 3
                    AND available_manager.is_active = 1 AND available_manager.deleted_at IS NULL
              ))");
        $conn->query("UPDATE evaluation_packages ep
            JOIN departments d ON d.department_id = ep.department_id
            JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
                AND rs.step_order = 1 AND rs.eligible_rank_category_id IN (3, 4)
            SET ep.consolidator_employee_id = NULL
            WHERE d.department_name <> 'Human Resources'
              AND ep.evaluation_type NOT IN ('Initial', 'Final')
              AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
              AND rs.action_status IN ('Pending', 'Waiting')
              AND rs.claimed_at IS NULL");
        // Open staff probationary reviews are shared by active department managers
        // and supervisors. A claimed review keeps its owner.
        $conn->query("UPDATE evaluation_package_route_steps rs
            JOIN evaluation_packages ep ON ep.package_id = rs.package_id
            JOIN evaluation_package_members pm ON pm.package_id = ep.package_id
            JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
            JOIN employees target ON target.employee_id = ev.employee_id
            JOIN departments d ON d.department_id = ep.department_id
            SET rs.eligible_rank_category_id = 4,
                rs.eligible_role = NULL,
                rs.reviewer_employee_id = NULL,
                rs.reviewer_user_id = NULL,
                rs.step_label = 'Department Manager or Supervisor - Probationary Review'
            WHERE ep.evaluation_type IN ('Initial', 'Final')
              AND d.department_name <> 'Human Resources'
              AND target.rank_category_id = 5
              AND EXISTS (SELECT 1 FROM employees reviewer
                  JOIN users reviewer_user ON reviewer_user.employee_id = reviewer.employee_id
                  WHERE reviewer.department_id = ep.department_id
                    AND reviewer.rank_category_id IN (3, 4)
                    AND reviewer.employment_status = 'Regular'
                    AND reviewer.is_active = 1 AND reviewer.deleted_at IS NULL
                    AND reviewer_user.role = 'Employee' AND reviewer_user.is_active = 1
                    AND reviewer_user.deleted_at IS NULL
                    AND COALESCE(reviewer_user.account_hold, 0) = 0)
              AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
              AND rs.step_order = 1 AND rs.action_status = 'Pending'
              AND rs.claimed_at IS NULL");
        // Ensure index on department_id exists before dropping uq_evaluation_package (as foreign key requires it)
        try {
            $conn->query("ALTER TABLE evaluation_packages ADD INDEX idx_package_dept (department_id)");
        } catch (mysqli_sql_exception $e) { /* Index may already exist. */ }
        // Drop the old unique key that prevents multiple packages per dept/template/period
        // (needed so that late-submission standalone packages can be created after an 'Approved and Applied' package).
        try {
            $conn->query("ALTER TABLE evaluation_packages DROP INDEX uq_evaluation_package");
        } catch (mysqli_sql_exception $e) { /* Already dropped or doesn't exist. */ }
        $ensured = true;
        return true;
    } catch (mysqli_sql_exception $e) {
        return false;
    }
}

/** Store signatures, the immediate-head recommendation, and probationary profile outcomes. */
function ensureProbationaryEvaluationSchema($conn)
{
    static $ensured = false;
    if ($ensured) return true;

    try {
        $conn->query("CREATE TABLE IF NOT EXISTS probationary_evaluation_reviews (
            evaluation_id INT NOT NULL PRIMARY KEY,
            recommendation VARCHAR(40) NULL,
            recommendation_reason TEXT NULL,
            immediate_head_user_id INT NULL,
            immediate_head_signature_data LONGTEXT NULL,
            immediate_head_signed_at DATETIME NULL,
            employee_acknowledged_by INT NULL,
            employee_ack_signature_data LONGTEXT NULL,
            employee_acknowledged_at DATETIME NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_probationary_review_evaluation FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE,
            CONSTRAINT fk_probationary_review_head FOREIGN KEY (immediate_head_user_id) REFERENCES users(user_id) ON DELETE SET NULL,
            CONSTRAINT fk_probationary_review_employee FOREIGN KEY (employee_acknowledged_by) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $conn->query("CREATE TABLE IF NOT EXISTS regularization_requests (
            request_id INT AUTO_INCREMENT PRIMARY KEY,
            evaluation_id INT NOT NULL UNIQUE,
            employee_id INT NOT NULL,
            recommended_by INT NOT NULL,
            recommendation_reason TEXT NOT NULL,
            status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
            decided_by INT NULL,
            decided_at DATETIME NULL,
            effective_date DATE NULL,
            decision_reason TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_regularization_status (status, created_at),
            CONSTRAINT fk_reg_request_eval FOREIGN KEY (evaluation_id) REFERENCES evaluations(evaluation_id) ON DELETE CASCADE,
            CONSTRAINT fk_reg_request_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $employee_columns = [];
        $result = $conn->query('SHOW COLUMNS FROM employees');
        while ($column = $result->fetch_assoc()) $employee_columns[$column['Field']] = true;
        $result->free();
        $additions = [
            'probationary_regularization_eligible' => "ALTER TABLE employees ADD COLUMN probationary_regularization_eligible TINYINT(1) NOT NULL DEFAULT 0",
            'probationary_eligible_evaluation_id' => "ALTER TABLE employees ADD COLUMN probationary_eligible_evaluation_id INT NULL",
            'probationary_eligible_at' => "ALTER TABLE employees ADD COLUMN probationary_eligible_at DATETIME NULL",
            'regularization_effective_date' => "ALTER TABLE employees ADD COLUMN regularization_effective_date DATE NULL",
            'probationary_next_evaluation_type' => "ALTER TABLE employees ADD COLUMN probationary_next_evaluation_type VARCHAR(20) NULL",
            'probationary_next_evaluation_due_date' => "ALTER TABLE employees ADD COLUMN probationary_next_evaluation_due_date DATE NULL",
        ];
        foreach ($additions as $column => $sql) {
            if (!isset($employee_columns[$column])) $conn->query($sql);
        }
        $ensured = true;
        return true;
    } catch (mysqli_sql_exception $e) {
        error_log('Unable to ensure probationary evaluation schema: ' . $e->getMessage());
        return false;
    }
}

/** Apply a finalized probationary outcome and regularize eligible employees. */
function hasApprovedInitialProbationaryEvaluation($conn, int $employee_id): bool
{
    if ($employee_id <= 0) return false;
    $stmt = $conn->prepare("SELECT 1 FROM evaluations
        WHERE employee_id = ? AND evaluation_type = 'Initial'
          AND status = 'Approved' AND deleted_at IS NULL LIMIT 1");
    $stmt->bind_param('i', $employee_id);
    $stmt->execute();
    $approved = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $approved;
}

function applyProbationaryEvaluationOutcome($conn, $evaluation_id)
{
    $evaluation_id = (int)$evaluation_id;
    if ($evaluation_id <= 0 || !ensureProbationaryEvaluationSchema($conn)) return false;
    $stmt = $conn->prepare("SELECT ev.employee_id, ev.evaluation_type, e.hire_date, e.employment_status,
            e.first_name, e.last_name, e.job_title,
            e.rank_category_id, d.department_name, per.recommendation, per.recommendation_reason,
            per.immediate_head_user_id
        FROM evaluations ev
        JOIN employees e ON e.employee_id = ev.employee_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN probationary_evaluation_reviews per ON per.evaluation_id = ev.evaluation_id
        WHERE ev.evaluation_id = ? AND ev.evaluation_type IN ('Initial','Final') LIMIT 1");
    $stmt->bind_param('i', $evaluation_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return false;
    $is_hr = strcasecmp((string)($row['department_name'] ?? ''), 'Human Resources') === 0;
    if (($row['employment_status'] ?? '') === 'Probationary'
        && $row['evaluation_type'] === 'Final'
        && !hasApprovedInitialProbationaryEvaluation($conn, (int)$row['employee_id'])) return false;
    if ($row['evaluation_type'] === 'Final'
        && !in_array($row['recommendation'] ?? '', ['Recommend regularization', 'Continue training'], true)) return false;

    $employee_id = (int)$row['employee_id'];
    // The immediate head's approved Final recommendation is the complete
    // HR Staff decision; HR Managers receive an informational notice only.
    $eligible = $row['recommendation'] === 'Recommend regularization'
        && (!$is_hr || $row['evaluation_type'] === 'Final') ? 1 : 0;
    $eligible_eval_id = $eligible ? $evaluation_id : null;
    $next_type = $is_hr ? ($eligible ? null : 'Final')
        : ($eligible ? null : ($row['evaluation_type'] === 'Initial' ? 'Final' : 'Initial'));
    $next_due_date = null;
    if ($next_type !== null && !empty($row['hire_date'])) {
        $next_due_date = date('Y-m-d', strtotime('+5 months', strtotime($row['hire_date'])));
    }
    $regularize = $row['evaluation_type'] === 'Final'
        && $eligible === 1 && ($row['employment_status'] ?? '') === 'Probationary';
    $update = $conn->prepare("UPDATE employees
        SET probationary_regularization_eligible = ?,
            probationary_eligible_evaluation_id = ?,
            probationary_eligible_at = IF(? = 1, NOW(), NULL),
            probationary_next_evaluation_type = ?,
            probationary_next_evaluation_due_date = ?,
            employment_status = IF(? = 1, 'Regular', employment_status),
            regularization_effective_date = IF(? = 1, CURDATE(), regularization_effective_date)
        WHERE employee_id = ?");
    $regularize_int = $regularize ? 1 : 0;
    $update->bind_param('iiissiii', $eligible, $eligible_eval_id, $eligible, $next_type, $next_due_date, $regularize_int, $regularize_int, $employee_id);
    $ok = $update->execute();
    $update->close();
    if ($ok && $regularize && $is_hr && (int)($row['rank_category_id'] ?? 0) === 3) {
        $hr_manager_recipients = $conn->prepare("SELECT u.user_id
            FROM users u
            JOIN employees hr_manager ON hr_manager.employee_id = u.employee_id
            JOIN departments hr_department ON hr_department.department_id = hr_manager.department_id
                AND hr_department.department_name = 'Human Resources'
            WHERE u.role = 'HR Manager' AND u.is_active = 1
              AND COALESCE(u.account_hold, 0) = 0 AND u.deleted_at IS NULL
              AND hr_manager.is_active = 1 AND hr_manager.deleted_at IS NULL
              AND hr_manager.employee_id <> ?");
        $hr_manager_recipients->bind_param('i', $employee_id);
        $hr_manager_recipients->execute();
        $hr_manager_users = $hr_manager_recipients->get_result()->fetch_all(MYSQLI_ASSOC);
        $hr_manager_recipients->close();

        $employee_name = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
        $department_name = (string)($row['department_name'] ?? 'Department');
        $job_title = (string)($row['job_title'] ?? 'Manager');
        $notification_message = $employee_name . ' (' . $job_title . ', ' . $department_name
            . ') was regularized after the Final probationary evaluation was approved. '
            . 'Please review any required HRIS access authorization separately; regularization does not automatically grant HRIS access.';
        foreach ($hr_manager_users as $hr_manager_user) {
            createNotification($conn, (int)$hr_manager_user['user_id'],
                'Manager-level probationary employee regularized', $notification_message,
                BASE_URL . '/manager/evaluation-history.php');
        }
    }
    return $ok;
}

/** Remove stale probationary eligibility markers from employees already regularized. */
function clearRegularizedEmployeeEligibility($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0 || !ensureProbationaryEvaluationSchema($conn)) return false;
    $stmt = $conn->prepare("UPDATE employees
        SET probationary_regularization_eligible = 0,
            probationary_next_evaluation_type = NULL,
            probationary_next_evaluation_due_date = NULL
        WHERE employee_id = ? AND employment_status = 'Regular'");
    $stmt->bind_param('i', $employee_id);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/** Activate approved HR Staff regularizations once their authorized date arrives. */
function applyDueStaffRegularizations($conn): void
{
    if (!ensureProbationaryEvaluationSchema($conn)) return;
    $due = $conn->query("SELECT request_id, employee_id, evaluation_id, decided_by FROM regularization_requests
        WHERE status = 'Approved' AND effective_date <= CURRENT_DATE()");
    while ($row = $due->fetch_assoc()) {
        $employee_id = (int)$row['employee_id'];
        $evaluation_id = (int)$row['evaluation_id'];
        $update = $conn->prepare("UPDATE employees SET employment_status = 'Regular', regularization_effective_date = ?,
            probationary_regularization_eligible = 0,
            probationary_eligible_evaluation_id = ?, probationary_eligible_at = COALESCE(probationary_eligible_at, NOW()),
            probationary_next_evaluation_type = NULL, probationary_next_evaluation_due_date = NULL
            WHERE employee_id = ? AND employment_status = 'Probationary'");
        $update->bind_param('sii', $row['effective_date'], $evaluation_id, $employee_id);
        $update->execute();
        $changed = $update->affected_rows === 1;
        $update->close();
        if ($changed) {
            notifyUsersForEmployee($conn, $employee_id, 'Congratulations on your regularization!',
                'Congratulations! Your HR Manager-approved regularization is now effective. Your employment status is Regular. You can view the update in My Employment.',
                BASE_URL . '/employee/my-employment.php');
            logAudit($conn, (int)$row['decided_by'], 'UPDATE', 'Employee', $employee_id,
                'Approved regularization took effect from request #' . (int)$row['request_id'] . '.',
                ['module' => 'Employee Management']);
        }
    }
}

/** Inform HR personnel when an outside-department probationary evaluation is complete. */
function notifyHRPersonnelOfCompletedProbationaryEvaluation($conn, $evaluation_id)
{
    $evaluation_id = (int)$evaluation_id;
    $stmt = $conn->prepare("SELECT ev.total_score, ev.evaluation_type, ev.status, ev.evaluation_id, ev.employee_id,
            e.first_name, e.last_name, e.job_title, e.department_id, d.department_name, et.template_name,
            per.recommendation, per.recommendation_reason, rr.status AS regularization_request_status,
            rr.decision_reason
        FROM evaluations ev
        JOIN employees e ON e.employee_id = ev.employee_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN evaluation_templates et ON et.template_id = ev.template_id
        LEFT JOIN probationary_evaluation_reviews per ON per.evaluation_id = ev.evaluation_id
        LEFT JOIN regularization_requests rr ON rr.evaluation_id = ev.evaluation_id
        WHERE ev.evaluation_id = ? LIMIT 1");
    $stmt->bind_param('i', $evaluation_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || $row['status'] !== 'Approved'
        || !in_array($row['evaluation_type'], ['Initial', 'Final'], true)
        || isHumanResourcesPackageDepartment($conn, (int)$row['department_id'])) return 0;

    $recipient_stmt = $conn->prepare("SELECT u.user_id, u.role FROM users u
        JOIN employees hr_employee ON hr_employee.employee_id = u.employee_id
        JOIN departments hr_department ON hr_department.department_id = hr_employee.department_id
            AND hr_department.department_name = 'Human Resources'
        WHERE u.role IN ('HR Supervisor','HR Manager','HR Staff') AND u.is_active = 1
          AND COALESCE(u.account_hold,0) = 0 AND u.deleted_at IS NULL
          AND hr_employee.is_active = 1 AND hr_employee.deleted_at IS NULL");
    $recipient_stmt->execute();
    $recipients = $recipient_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $recipient_stmt->close();

    $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $message = $name . ' (' . ($row['department_name'] ?? 'Department') . ' - ' . ($row['job_title'] ?? 'Probationary')
        . ') completed the ' . $row['evaluation_type'] . ' probationary evaluation. Final score: '
        . number_format((float)$row['total_score'], 2) . '. This is an informational HR record; no further HR approval is required.';
    if ($row['evaluation_type'] === 'Final') {
        $reason = trim((string)($row['recommendation_reason'] ?? ''));
        $message .= ' Recommendation: ' . ($row['recommendation'] ?: 'Not recorded')
            . '. Reason: ' . ($reason !== '' ? $reason : 'Not provided') . '.';
        if (!empty($row['regularization_request_status'])) {
            $message .= ' Regularization record status: ' . $row['regularization_request_status'] . '.';
            if (!empty($row['decision_reason'])) $message .= ' Decision reason: ' . trim((string)$row['decision_reason']);
        }
    }
    $title = 'Probationary evaluation completed';
    foreach ($recipients as $recipient) {
        $history_portal = match ($recipient['role']) { 'HR Supervisor' => 'supervisor', 'HR Staff' => 'staff', default => 'manager' };
        $link = BASE_URL . '/' . $history_portal . '/evaluation-history.php?evaluation_id=' . $evaluation_id;
        $existing = $conn->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND title = ? AND link = ? LIMIT 1');
        $existing->bind_param('iss', $recipient['user_id'], $title, $link);
        $existing->execute();
        $already_notified = (bool)$existing->get_result()->fetch_row();
        $existing->close();
        if (!$already_notified) createNotification($conn, (int)$recipient['user_id'], $title, $message, $link, 'probation', 0);
    }
    return count($recipients);
}

/** Notify active regular department managers when a staff probationary cycle continues. */
function notifyDepartmentManagersOfProbationaryOutcome($conn, int $evaluation_id): int
{
    $stmt = $conn->prepare("SELECT ev.evaluation_type, ev.total_score, e.department_id,
            e.first_name, e.last_name, e.job_title, e.employment_status,
            d.department_name, per.recommendation, per.recommendation_reason
        FROM evaluations ev
        JOIN employees e ON e.employee_id = ev.employee_id
        JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN probationary_evaluation_reviews per ON per.evaluation_id = ev.evaluation_id
        WHERE ev.evaluation_id = ? LIMIT 1");
    $stmt->bind_param('i', $evaluation_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || $row['evaluation_type'] !== 'Final'
        || strcasecmp((string)$row['department_name'], 'Human Resources') === 0) return 0;

    // A completed regularization is an HR-only informational event. Department
    // managers must not receive the staff regularization-completed notice.
    $regularized = ($row['recommendation'] ?? '') === 'Recommend regularization'
        && ($row['employment_status'] ?? '') === 'Regular';
    if ($regularized) return 0;

    $recipients_stmt = $conn->prepare("SELECT DISTINCT u.user_id
        FROM users u JOIN employees manager ON manager.employee_id = u.employee_id
        WHERE manager.department_id = ? AND manager.rank_category_id = 3
          AND manager.employment_status = 'Regular' AND manager.is_active = 1
          AND manager.deleted_at IS NULL AND u.role = 'Employee' AND u.is_active = 1
          AND COALESCE(u.account_hold, 0) = 0 AND u.deleted_at IS NULL");
    $department_id = (int)$row['department_id'];
    $recipients_stmt->bind_param('i', $department_id);
    $recipients_stmt->execute();
    $recipients = $recipients_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $recipients_stmt->close();

    $employee_name = trim((string)$row['first_name'] . ' ' . (string)$row['last_name']);
    $message = $employee_name . ' (' . ($row['job_title'] ?? 'Staff') . ') completed the Final probationary evaluation. '
        . 'The Department Supervisor recorded: ' . ($row['recommendation'] ?: 'No recommendation') . '. '
        . 'The employee remains Probationary for the next evaluation cycle.'
        . ' Final score: ' . number_format((float)$row['total_score'], 2) . '.';
    $count = 0;
    foreach ($recipients as $recipient) {
        createNotification($conn, (int)$recipient['user_id'],
            'Staff probationary evaluation completed',
            $message, BASE_URL . '/employee/team-evaluation-history.php', 'probation', 0);
        $count++;
    }
    return $count;
}

/** Inform HR Managers after an HR Staff probationary result is finalized by an HR Supervisor. */
function notifyHrManagersOfStaffProbationaryApproval($conn, $evaluation_id)
{
    $evaluation_id = (int)$evaluation_id;
    $stmt = $conn->prepare("SELECT ev.evaluation_type, ev.total_score, e.first_name, e.last_name,
            e.job_title, e.employment_status, per.recommendation, per.recommendation_reason
        FROM evaluations ev
        JOIN employees e ON e.employee_id = ev.employee_id
        JOIN departments d ON d.department_id = e.department_id AND d.department_name = 'Human Resources'
        LEFT JOIN probationary_evaluation_reviews per ON per.evaluation_id = ev.evaluation_id
        WHERE ev.evaluation_id = ? AND ev.status = 'Approved' AND e.rank_category_id = 5 LIMIT 1");
    $stmt->bind_param('i', $evaluation_id);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$result) return 0;
    $recipients = $conn->query("SELECT u.user_id FROM users u
        JOIN employees e ON e.employee_id = u.employee_id
        JOIN departments d ON d.department_id = e.department_id AND d.department_name = 'Human Resources'
        WHERE u.role = 'HR Manager' AND u.is_active = 1 AND u.deleted_at IS NULL
          AND COALESCE(u.account_hold, 0) = 0 AND e.is_active = 1 AND e.deleted_at IS NULL");
    $is_regularized = ($result['employment_status'] ?? '') === 'Regular';
    $message = trim($result['first_name'] . ' ' . $result['last_name']) . ' (' . $result['job_title'] . ') had an HR Supervisor-approved '
        . $result['evaluation_type'] . ' probationary evaluation. Score: ' . number_format((float)$result['total_score'], 2)
        . '/4. Recommendation: ' . ($result['recommendation'] ?: 'Not recorded')
        . '. Reason: ' . ($result['recommendation_reason'] ?: 'Not provided')
        . '. Employment status: ' . ($is_regularized ? 'Regular' : 'Probationary')
        . ". The HR Supervisor's approved recommendation is final; no additional HR Manager approval is required. This notice is for HR visibility and analytics.";
    $count = 0;
    while ($recipient = $recipients->fetch_assoc()) {
        createNotification($conn, (int)$recipient['user_id'],
            'HR Staff probationary evaluation finalized',
            $message, BASE_URL . '/manager/evaluation-history.php?evaluation_id=' . $evaluation_id);
        $count++;
    }
    return $count;
}

/**
 * Add position-targeting and individual reporting-review storage to existing installs.
 */
function ensureHierarchicalEvaluationSchema($conn)
{
    static $ensured = false;
    if ($ensured) return true;
    if (!ensureEvaluationWorkflowSchema($conn)) return false;

    try {
        $template_columns = [];
        $result = $conn->query('SHOW COLUMNS FROM evaluation_templates');
        while ($column = $result->fetch_assoc()) $template_columns[$column['Field']] = true;
        $template_changes = [
            'target_department_id' => 'ALTER TABLE evaluation_templates ADD COLUMN target_department_id INT NULL AFTER target_department',
            'target_job_title_id' => 'ALTER TABLE evaluation_templates ADD COLUMN target_job_title_id INT NULL AFTER target_department_id',
            'behavior_framework_code' => 'ALTER TABLE evaluation_templates ADD COLUMN behavior_framework_code VARCHAR(80) NULL AFTER target_job_title_id',
            'behavior_framework_version' => 'ALTER TABLE evaluation_templates ADD COLUMN behavior_framework_version VARCHAR(40) NULL AFTER behavior_framework_code',
        ];
        foreach ($template_changes as $column => $sql) {
            if (!isset($template_columns[$column])) $conn->query($sql);
        }

        $conn->query("CREATE TABLE IF NOT EXISTS evaluation_template_positions (
            evaluation_template_position_id INT AUTO_INCREMENT PRIMARY KEY,
            template_id INT NOT NULL,
            job_title_id INT NOT NULL,
            UNIQUE KEY uq_evaluation_template_position (template_id, job_title_id),
            INDEX idx_evaluation_template_position (job_title_id),
            CONSTRAINT fk_etp_template FOREIGN KEY (template_id) REFERENCES evaluation_templates(template_id) ON DELETE CASCADE,
            CONSTRAINT fk_etp_job_title FOREIGN KEY (job_title_id) REFERENCES job_titles(job_title_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("INSERT IGNORE INTO evaluation_template_positions (template_id, job_title_id)
            SELECT template_id, target_job_title_id FROM evaluation_templates
            WHERE target_job_title_id IS NOT NULL AND target_job_title_id > 0");
        $user_columns = [];
        $result = $conn->query("SHOW COLUMNS FROM users LIKE 'role'");
        if ($row = $result->fetch_assoc()) $user_columns['role'] = $row['Type'];
        if (!empty($user_columns['role']) && (
            strpos($user_columns['role'], "'President and CEO'") === false
            || strpos($user_columns['role'], "'Regular Admin'") === false
        )) {
            $conn->query("ALTER TABLE users MODIFY COLUMN role ENUM('Admin','HR Manager','HR Supervisor','HR Staff','Employee','President and CEO','Regular Admin') NOT NULL");
        }
        $ensured = true;
        return true;
    } catch (mysqli_sql_exception $e) {
        error_log('Unable to ensure hierarchical evaluation schema: ' . $e->getMessage());
        return false;
    }
}

function isPresidentUserAccount(mysqli $conn, int $userId): bool
{
    if ($userId <= 0) return false;
    $stmt = $conn->prepare("SELECT u.role, e.rank_category_id, COALESCE(jt.job_title, e.job_title) AS position_title
        FROM users u
        LEFT JOIN employees e ON e.employee_id = u.employee_id
        LEFT JOIN job_titles jt ON jt.job_title_id = e.job_title_id
        WHERE u.user_id = ? AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0 AND u.deleted_at IS NULL
        LIMIT 1");
    if (!$stmt) return false;
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return false;
    if (($row['role'] ?? '') === 'President and CEO') return true;
    return in_array((int)($row['rank_category_id'] ?? 0), [1, 2], true)
        && (bool)preg_match('/president|chief executive officer|\bceo\b/i', (string)($row['position_title'] ?? ''));
}

function getEvaluationTemplateCreatorContext($conn, $user_id)
{
    $stmt = $conn->prepare("SELECT u.role, e.employee_id, e.department_id, e.job_title_id, e.rank_category_id,
            jt.job_title AS position_title, d.department_name, jt.rank_category_id AS position_rank,
            jt.is_active AS position_active, e.is_active AS employee_active, e.deleted_at AS employee_deleted,
            e.employment_status, jt.department_id AS position_department
        FROM users u
        LEFT JOIN employees e ON e.employee_id = u.employee_id
        LEFT JOIN job_titles jt ON jt.job_title_id = e.job_title_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE u.user_id = ? AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0
          AND u.deleted_at IS NULL LIMIT 1");
    $user_id = (int) $user_id;
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $context = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$context) return null;

    $role = (string) $context['role'];
    if ($role === 'HR Staff') {
        require_once __DIR__ . '/staff-employee-access.php';
        $context['staff_form_access'] = staffCanManageEmployees($conn, $user_id);
    }
    $is_ceo = $role === 'President and CEO'
        || (in_array((int)($context['rank_category_id'] ?? 0), [1, 2], true)
            && preg_match('/president|chief executive officer|\bceo\b/i', (string)($context['position_title'] ?? '')));
    // Form-authoring eligibility follows the configured organization tree:
    // any supported employee account with active direct-report positions can create.
    $has_direct_report_positions = false;
    if (in_array($role, ['Employee', 'HR Manager', 'HR Supervisor'], true)) {
        $creator_positions = getEvaluationTemplateCreatorPositionIds($conn, $context);
        if ($creator_positions) {
            $position_ids = implode(',', array_map('intval', $creator_positions));
            $has_direct_report_positions = (bool)$conn->query("SELECT 1 FROM job_titles WHERE reports_to IN ($position_ids) AND is_active = 1 LIMIT 1")->fetch_row();
        }
    }
    $context['can_create_manager_form'] = !$is_ceo && in_array($role, ['Employee','HR Manager'], true)
        && (int)$context['position_rank'] === 3 && (int)$context['rank_category_id'] === 3
        && $context['employee_active'] && !$context['employee_deleted'] && $context['position_active']
        && $context['employment_status'] === 'Regular' && (int)$context['department_id'] > 0
        && (int)$context['position_department'] === (int)$context['department_id'];
    $context['vp_self_year'] = null;
    if ($role === 'Employee' && $context['employee_active'] && !$context['employee_deleted']
        && $context['position_active'] && $context['employment_status'] === 'Regular'
        && (int)$context['department_id'] === (int)$context['position_department']
        && preg_match('/^(VP |Vice President )/i', $context['position_title'] ?? '')) {
        ensureAnnualVpSettings($conn);
        foreach ([(int)date('Y'), (int)date('Y') + 1] as $year) {
            if (!annualReviewOnlyVp($conn, $context, "$year-12-31")) {
                $context['vp_self_year'] = $year;
                break;
            }
        }
    }
    $can_create = !$is_ceo && ($has_direct_report_positions || $context['can_create_manager_form'] || $context['vp_self_year']);
    $context['is_ceo'] = $is_ceo;
    $context['can_create_templates'] = $can_create;
    return $context;
}

/** HR Manager levels share the HR department's supervisor form targets. */
function getEvaluationTemplateCreatorPositionIds($conn, $context): array
{
    $position_id = (int)($context['job_title_id'] ?? 0);
    if ($position_id <= 0) return [];
    if (($context['role'] ?? '') === 'HR Supervisor'
        && strcasecmp((string)($context['department_name'] ?? ''), 'Human Resources') === 0
        && ($context['position_title'] ?? '') === 'HR Supervisor II') {
        $primary = annualQuery($conn, "SELECT job_title_id FROM job_titles
            WHERE department_id=? AND job_title='HR Supervisor I' AND rank_category_id=4 AND is_active=1 LIMIT 1",
            [(int)$context['department_id']])[0]['job_title_id'] ?? 0;
        if ($primary && effectiveHRSupervisorPosition($conn, (int)$primary, (int)$context['department_id']) === $position_id) {
            return [$position_id, (int)$primary];
        }
    }
    if (($context['role'] ?? '') !== 'HR Manager'
        || strcasecmp((string)($context['department_name'] ?? ''), 'Human Resources') !== 0
        || !preg_match('/^HR Manager\b/i', (string)($context['position_title'] ?? ''))) {
        return [$position_id];
    }
    $department_id = (int)$context['department_id'];
    $stmt = $conn->prepare("SELECT job_title_id FROM job_titles
        WHERE department_id = ? AND rank_category_id = 3 AND job_title LIKE 'HR Manager%'
          AND is_active = 1");
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'job_title_id'));
    $stmt->close();
    return $ids;
}

function canViewEvaluationTemplates($context)
{
    if (!$context) return false;
    if (($context['role'] ?? '') === 'HR Staff') return !empty($context['staff_form_access']);
    if (!empty($context['is_ceo']) || ($context['role'] ?? '') === 'President and CEO') return false;
    return in_array((string)($context['role'] ?? ''), [
        'HR Manager',
        'HR Supervisor',
    ], true) || !empty($context['can_create_templates']);
}

function isEvaluationTemplateOwner($conn, $template_id, $user_id)
{
    $stmt = $conn->prepare('SELECT 1 FROM evaluation_templates WHERE template_id = ? AND created_by = ? LIMIT 1');
    $template_id = (int)$template_id;
    $user_id = (int)$user_id;
    $stmt->bind_param('ii', $template_id, $user_id);
    $stmt->execute();
    $is_owner = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $is_owner;
}

/** Form owners and active same-department, same-rank manager/supervisor peers can manage a template. */
function canManageEvaluationTemplate($conn, $template_id, $user_id)
{
    $stmt = $conn->prepare("SELECT et.created_by,
            viewer.role AS viewer_role, viewer_emp.employee_id AS viewer_employee_id,
            viewer_emp.department_id AS viewer_department_id, viewer_emp.rank_category_id AS viewer_rank,
            viewer_position.job_title AS viewer_position_title,
            creator.role AS creator_role, creator_emp.employee_id AS creator_employee_id,
            creator_emp.department_id AS creator_department_id, creator_emp.rank_category_id AS creator_rank,
            creator_emp.is_active AS creator_employee_active, creator_emp.deleted_at AS creator_employee_deleted_at,
            creator.is_active AS creator_user_active, creator.account_hold AS creator_account_hold,
            creator.deleted_at AS creator_user_deleted_at, creator_position.job_title AS creator_position_title
        FROM evaluation_templates et
        JOIN users viewer ON viewer.user_id = ? AND viewer.is_active = 1 AND COALESCE(viewer.account_hold, 0) = 0 AND viewer.deleted_at IS NULL
        LEFT JOIN employees viewer_emp ON viewer_emp.employee_id = viewer.employee_id
        LEFT JOIN job_titles viewer_position ON viewer_position.job_title_id = viewer_emp.job_title_id
        LEFT JOIN users creator ON creator.user_id = et.created_by
        LEFT JOIN employees creator_emp ON creator_emp.employee_id = creator.employee_id
        LEFT JOIN job_titles creator_position ON creator_position.job_title_id = creator_emp.job_title_id
        WHERE et.template_id = ? LIMIT 1");
    $user_id = (int)$user_id;
    $template_id = (int)$template_id;
    $stmt->bind_param('ii', $user_id, $template_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return false;
    $viewer_is_ceo = $row['viewer_role'] === 'President and CEO'
        || (in_array((int)($row['viewer_rank'] ?? 0), [1, 2], true)
            && preg_match('/president|chief executive officer|\\bceo\\b/i', (string)($row['viewer_position_title'] ?? '')));
    if ($viewer_is_ceo) return false;
    if ((int)$row['created_by'] === $user_id) return true;
    $peer_roles = ['Employee', 'HR Manager', 'HR Supervisor'];
    $viewer_rank = (int)($row['viewer_rank'] ?? 0);
    $creator_rank = (int)($row['creator_rank'] ?? 0);
    $viewer_department = (int)($row['viewer_department_id'] ?? 0);
    $creator_department = (int)($row['creator_department_id'] ?? 0);
    return in_array($row['viewer_role'], $peer_roles, true)
        && in_array($row['creator_role'], $peer_roles, true)
        && in_array($viewer_rank, [3, 4], true) && $viewer_rank === $creator_rank
        && $viewer_department > 0 && $viewer_department === $creator_department
        && (int)($row['viewer_employee_id'] ?? 0) > 0
        && !empty($row['creator_employee_active']) && empty($row['creator_employee_deleted_at'])
        && !empty($row['creator_user_active']) && empty($row['creator_account_hold'])
        && empty($row['creator_user_deleted_at']);
}

function sharedManagerFormPositions($conn, array $context): array
{
    if (empty($context['can_create_manager_form'])) return [];
    return annualQuery($conn, "SELECT job_title_id,job_title,department_id FROM job_titles
        WHERE department_id=? AND rank_category_id=3 AND is_active=1 ORDER BY job_title",
        [(int)$context['department_id']]);
}

function getEvaluationTemplateTargetPositions($conn, $context, $department_id = 0)
{
    if (!$context || empty($context['can_create_templates'])) return [];
    $department_id = (int) $department_id;
    $creator_positions = getEvaluationTemplateCreatorPositionIds($conn, $context);
    if (!$creator_positions) return [];
    $position_ids = implode(',', array_map('intval', $creator_positions));
    $stmt = $conn->prepare("SELECT job_title_id, job_title, department_id
        FROM job_titles WHERE (? = 0 OR department_id = ?)
          AND is_active = 1 AND reports_to IN ($position_ids) ORDER BY department_id, job_title");
    $stmt->bind_param('ii', $department_id, $department_id);
    $stmt->execute();
    $positions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $positions;
}

/** Probationary forms target the creator's intended employee level, not the whole department. */
function getProbationaryTemplateTargetPositions($conn, $context, $department_id = 0)
{
    if (!$context || empty($context['can_create_templates'])) return [];
    $department_id = (int)$department_id;
    $creator_positions = getEvaluationTemplateCreatorPositionIds($conn, $context);
    if (!$creator_positions) return [];
    $position_ids = implode(',', array_map('intval', $creator_positions));
    $stmt = $conn->prepare("SELECT job_title_id, job_title, department_id FROM job_titles
        WHERE department_id = ? AND reports_to IN ($position_ids) AND is_active = 1 ORDER BY job_title");
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    $positions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $positions;
}

/** Legacy probationary forms without position-map rows must match the creator's direct reports. */
function probationaryTemplateLegacyRankSql($alias, $employee_position_id)
{
    $alias = in_array($alias, ['et', 'evaluation_templates'], true) ? $alias : 'et';
    $employee_position_id = (int)$employee_position_id;
    if ($employee_position_id <= 0) return "($alias.evaluation_type NOT IN ('Initial', 'Final'))";
    return "($alias.evaluation_type NOT IN ('Initial', 'Final') OR EXISTS (
        SELECT 1 FROM users template_creator
        JOIN employees creator_employee ON creator_employee.employee_id = template_creator.employee_id
        JOIN job_titles target_position ON target_position.job_title_id = $employee_position_id
            AND target_position.reports_to = creator_employee.job_title_id
        WHERE template_creator.user_id = $alias.created_by
    ))";
}

function getEvaluationTemplateTargetPositionIds($conn, $template_id)
{
    if (!ensureHierarchicalEvaluationSchema($conn)) return [];
    $template_id = (int)$template_id;
    $stmt = $conn->prepare('SELECT job_title_id FROM evaluation_template_positions WHERE template_id = ? ORDER BY job_title_id');
    $stmt->bind_param('i', $template_id);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'job_title_id'));
    $stmt->close();
    if ($ids) return $ids;

    $legacy = $conn->prepare('SELECT target_job_title_id FROM evaluation_templates WHERE template_id = ? LIMIT 1');
    $legacy->bind_param('i', $template_id);
    $legacy->execute();
    $row = $legacy->get_result()->fetch_assoc();
    $legacy->close();
    $legacy_id = (int)($row['target_job_title_id'] ?? 0);
    return $legacy_id > 0 ? [$legacy_id] : [];
}

function getAllowedEvaluationTypesForEmploymentStatus($employment_status)
{
    $non_regular_statuses = ['OJT', 'Trainee', 'Probationary', 'Project Based', 'Project-Based'];
    return in_array((string)$employment_status, $non_regular_statuses, true)
        ? ['Initial', 'Final']
        : ['Annual'];
}

function saveEvaluationTemplateTargetPositionIds($conn, $template_id, array $position_ids)
{
    if (!ensureHierarchicalEvaluationSchema($conn)) return false;
    $template_id = (int)$template_id;
    $position_ids = array_values(array_unique(array_filter(array_map('intval', $position_ids), static function ($id) {
        return $id > 0;
    })));
    $delete = $conn->prepare('DELETE FROM evaluation_template_positions WHERE template_id = ?');
    $delete->bind_param('i', $template_id);
    $delete->execute();
    $delete->close();
    if (!$position_ids) return true;

    $insert = $conn->prepare('INSERT INTO evaluation_template_positions (template_id, job_title_id) VALUES (?, ?)');
    foreach ($position_ids as $position_id) {
        $insert->bind_param('ii', $template_id, $position_id);
        $insert->execute();
    }
    $insert->close();
    return true;
}

function evaluationBehaviorFrameworkMatchesExisting($conn, $framework_code, $framework_version, $behavior_names, $behavior_kpis, $exclude_template_id = 0)
{
    $framework_code = trim((string)$framework_code);
    $framework_version = trim((string)$framework_version);
    if ($framework_code === '' && $framework_version === '') return true;
    if ($framework_code === '' || $framework_version === '') return false;

    $stmt = $conn->prepare("SELECT template_id FROM evaluation_templates
        WHERE behavior_framework_code = ? AND behavior_framework_version = ?
          AND status = 'Active' AND deleted_at IS NULL AND template_id <> ?");
    $exclude_template_id = (int)$exclude_template_id;
    $stmt->bind_param('ssi', $framework_code, $framework_version, $exclude_template_id);
    $stmt->execute();
    $template_ids = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if (!$template_ids) return true;

    $expected = [];
    foreach ($behavior_names as $index => $name) {
        $name = mb_strtolower(trim((string)$name));
        if ($name === '') continue;
        $expected[] = [$name, mb_strtolower(trim((string)($behavior_kpis[$index] ?? '')))];
    }
    sort($expected);

    $criteria = $conn->prepare("SELECT criterion_name, kpi_description
        FROM evaluation_criteria WHERE template_id = ? AND section = 'Behavior'");
    foreach ($template_ids as $row) {
        $template_id = (int)$row['template_id'];
        $criteria->bind_param('i', $template_id);
        $criteria->execute();
        $result = $criteria->get_result();
        $existing = [];
        while ($item = $result->fetch_assoc()) {
            $existing[] = [
                mb_strtolower(trim((string)$item['criterion_name'])),
                mb_strtolower(trim((string)($item['kpi_description'] ?? '')))
            ];
        }
        sort($existing);
        if ($existing !== $expected) {
            $criteria->close();
            return false;
        }
    }
    $criteria->close();
    return true;
}


function positionReportsToWouldCreateCycle($conn, $position_id, $parent_position_id)
{
    $position_id = (int) $position_id;
    $parent_position_id = (int) $parent_position_id;
    if ($position_id <= 0 || $parent_position_id <= 0) return false;
    if ($position_id === $parent_position_id) return true;
    $seen = [];
    while ($parent_position_id > 0 && !isset($seen[$parent_position_id])) {
        if ($parent_position_id === $position_id) return true;
        $seen[$parent_position_id] = true;
        $stmt = $conn->prepare('SELECT reports_to FROM job_titles WHERE job_title_id = ? LIMIT 1');
        $stmt->bind_param('i', $parent_position_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $parent_position_id = !empty($row['reports_to']) ? (int) $row['reports_to'] : 0;
    }
    return false;
}

function isHumanResourcesPackageDepartment($conn, $department_id)
{
    $department_id = (int) $department_id;
    if ($department_id <= 0) return false;
    $stmt = $conn->prepare("SELECT 1 FROM departments WHERE department_id = ? AND department_name = 'Human Resources' LIMIT 1");
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    $is_hr = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $is_hr;
}

function getOrganizationPackageConsolidator($conn, $department_id)
{
    if (isHumanResourcesPackageDepartment($conn, $department_id)) {
        $stmt = $conn->prepare("SELECT e.employee_id, u.user_id
            FROM employees e
            JOIN users u ON u.employee_id = e.employee_id AND u.role = 'HR Supervisor'
                AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0
            WHERE e.department_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL
            ORDER BY e.employee_id
            LIMIT 1");
    } else {
        $stmt = $conn->prepare("SELECT e.employee_id, u.user_id
            FROM employees e JOIN users u ON u.employee_id = e.employee_id AND u.is_active = 1
            WHERE e.department_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL
            ORDER BY CASE WHEN e.rank_category_id = 4 THEN 0 WHEN e.rank_category_id = 3 THEN 1 ELSE 2 END, e.employee_id
            LIMIT 1");
    }
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Return whether a non-HR department has an active Employee Portal reviewer for a rank category. */
function hasOrganizationPackageRankReviewer($conn, $department_id, $rank_category_id)
{
    $department_id = (int) $department_id;
    $rank_category_id = (int) $rank_category_id;
    if ($department_id <= 0 || !in_array($rank_category_id, [1, 3, 4], true)) return false;
    $stmt = $conn->prepare("SELECT 1
        FROM employees e
        JOIN users u ON u.employee_id = e.employee_id AND u.role = 'Employee'
            AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0 AND u.deleted_at IS NULL
        WHERE e.department_id = ? AND e.rank_category_id = ?
          AND e.is_active = 1 AND e.deleted_at IS NULL
        LIMIT 1");
    $stmt->bind_param('ii', $department_id, $rank_category_id);
    $stmt->execute();
    $has_reviewer = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $has_reviewer;
}

function isOrganizationPackageGroupRoutedDepartment($conn, $department_id)
{
    if (isHumanResourcesPackageDepartment($conn, $department_id)) return true;
    return hasOrganizationPackageRankReviewer($conn, $department_id, 4)
        || hasOrganizationPackageRankReviewer($conn, $department_id, 3);
}

/**
 * Append one governance step to a package route.
 * Supports 'Board of Directors', 'Audit Committee', 'President', and 'Division VP' (department-specific).
 * Returns the next step_order after a successful insert, or the same order if no approver is found.
 */
function appendOrganizationGovernanceRouteStep($conn, $package_id, $order, $governance_type, $step_label, $department_id = null)
{
    $package_id = (int) $package_id;
    $order = (int) $order;
    $department_id = $department_id ? (int) $department_id : null;

    // For Division VP: match by governance_type + department_id.
    // For all others (Board, Audit, President): department_id is NULL (company-wide).
    if ($department_id !== null) {
        $stmt = $conn->prepare("SELECT ega.employee_id, COALESCE(u.user_id, ega.user_id) AS user_id
            FROM evaluation_governance_approvers ega
            JOIN employees e ON e.employee_id = ega.employee_id AND e.is_active = 1
            LEFT JOIN users u ON u.employee_id = ega.employee_id AND u.is_active = 1
            WHERE ega.governance_type = ? AND ega.department_id = ? AND ega.is_active = 1
            ORDER BY (u.role != 'Employee') DESC, ega.governance_approver_id LIMIT 1");
        $stmt->bind_param('si', $governance_type, $department_id);
    } else {
        $stmt = $conn->prepare("SELECT ega.employee_id, COALESCE(u.user_id, ega.user_id) AS user_id
            FROM evaluation_governance_approvers ega
            JOIN employees e ON e.employee_id = ega.employee_id AND e.is_active = 1
            LEFT JOIN users u ON u.employee_id = ega.employee_id AND u.is_active = 1
            WHERE ega.governance_type = ? AND ega.department_id IS NULL AND ega.is_active = 1
            ORDER BY (u.role != 'Employee') DESC, ega.governance_approver_id LIMIT 1");
        $stmt->bind_param('s', $governance_type);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return $order;
    }

    $route = $conn->prepare("INSERT INTO evaluation_package_route_steps
        (package_id, step_order, reviewer_employee_id, reviewer_user_id, step_label, step_type, action_status)
        VALUES (?, ?, ?, ?, ?, 'Governance', 'Waiting')");
    $reviewer_employee_id = !empty($row['employee_id']) ? (int) $row['employee_id'] : null;
    $reviewer_user_id = !empty($row['user_id']) ? (int) $row['user_id'] : null;
    $route->bind_param('iiiis', $package_id, $order, $reviewer_employee_id, $reviewer_user_id, $step_label);
    $route->execute();
    $route->close();
    return $order + 1;
}

function normalizeOrganizationPackageRouteOrders($conn, $package_id)
{
    $package_id = (int)$package_id;
    $steps_result = $conn->query("SELECT package_route_step_id, step_order
        FROM evaluation_package_route_steps
        WHERE package_id = $package_id
        ORDER BY step_order, package_route_step_id");
    if (!$steps_result) {
        return false;
    }

    $steps = $steps_result->fetch_all(MYSQLI_ASSOC);
    $steps_result->free();
    if (!$steps) {
        return true;
    }

    $has_gap = false;
    foreach ($steps as $index => $step) {
        if ((int)$step['step_order'] !== $index + 1) {
            $has_gap = true;
            break;
        }
    }
    if (!$has_gap) {
        return true;
    }

    $current_result = $conn->query("SELECT current_step_order
        FROM evaluation_packages WHERE package_id = $package_id LIMIT 1");
    $current_order = $current_result ? (int)($current_result->fetch_assoc()['current_step_order'] ?? 0) : 0;
    if ($current_result) {
        $current_result->free();
    }

    $current_step_id = null;
    $max_order = max(array_map(static fn($step) => (int)$step['step_order'], $steps));
    foreach ($steps as $step) {
        if ((int)$step['step_order'] === $current_order) {
            $current_step_id = (int)$step['package_route_step_id'];
            break;
        }
    }

    $move_stmt = $conn->prepare('UPDATE evaluation_package_route_steps SET step_order = ? WHERE package_route_step_id = ?');
    if (!$move_stmt) {
        throw new RuntimeException('Unable to prepare package route order normalization.');
    }

    foreach ($steps as $index => $step) {
        $temporary_order = $max_order + $index + 1;
        $step_id = (int)$step['package_route_step_id'];
        $move_stmt->bind_param('ii', $temporary_order, $step_id);
        $move_stmt->execute();
    }

    $normalized_current_order = null;
    foreach ($steps as $index => $step) {
        $normalized_order = $index + 1;
        $step_id = (int)$step['package_route_step_id'];
        $move_stmt->bind_param('ii', $normalized_order, $step_id);
        $move_stmt->execute();
        if ($current_step_id === $step_id) {
            $normalized_current_order = $normalized_order;
        }
    }
    $move_stmt->close();

    if ($normalized_current_order !== null) {
        $package_stmt = $conn->prepare('UPDATE evaluation_packages SET current_step_order = ? WHERE package_id = ?');
        if (!$package_stmt) {
            throw new RuntimeException('Unable to prepare package current-step normalization.');
        }
        $package_stmt->bind_param('ii', $normalized_current_order, $package_id);
        $package_stmt->execute();
        $package_stmt->close();
    }

    return true;
}

/**
 * Fetch the designated official for a given governance role and department.
 * Returns ['user_id' => int|null, 'employee_id' => int|null, 'job_title' => string, 'full_name' => string] or null.
 */
function getDepartmentDesignatedOfficial($conn, $governance_type, $department_id = null)
{
    $department_id = $department_id ? (int) $department_id : null;
    if ($department_id !== null) {
        $stmt = $conn->prepare("SELECT ega.employee_id, COALESCE(u.user_id, ega.user_id) AS user_id,
            TRIM(CONCAT(e.first_name, ' ', IFNULL(CONCAT(e.middle_name, ' '), ''), e.last_name)) AS full_name,
            COALESCE(e.job_title, u.role, '') AS job_title
            FROM evaluation_governance_approvers ega
            JOIN employees e ON e.employee_id = ega.employee_id AND e.is_active = 1
            LEFT JOIN users u ON u.employee_id = ega.employee_id AND u.is_active = 1
            WHERE ega.governance_type = ? AND ega.department_id = ? AND ega.is_active = 1
            ORDER BY (u.role != 'Employee') DESC, ega.governance_approver_id LIMIT 1");
        $stmt->bind_param('si', $governance_type, $department_id);
    } else {
        $stmt = $conn->prepare("SELECT ega.employee_id, COALESCE(u.user_id, ega.user_id) AS user_id,
            TRIM(CONCAT(e.first_name, ' ', IFNULL(CONCAT(e.middle_name, ' '), ''), e.last_name)) AS full_name,
            COALESCE(e.job_title, u.role, '') AS job_title
            FROM evaluation_governance_approvers ega
            JOIN employees e ON e.employee_id = ega.employee_id AND e.is_active = 1
            LEFT JOIN users u ON u.employee_id = ega.employee_id AND u.is_active = 1
            WHERE ega.governance_type = ? AND ega.department_id IS NULL AND ega.is_active = 1
            ORDER BY (u.role != 'Employee') DESC, ega.governance_approver_id LIMIT 1");
        $stmt->bind_param('s', $governance_type);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Detect if a job title name corresponds to a corporate governance role.
 * Returns 'President', 'Audit Committee', 'Board of Directors', 'Division VP', or null.
 */
function autoDetectGovernanceRoleFromJobTitle($job_title)
{
    $jt = strtolower(trim((string)$job_title));
    if ($jt === '') return null;

    // 1. Board of Directors
    if (str_contains($jt, 'board of director') || str_contains($jt, 'board member') || str_contains($jt, 'board chairman') || str_contains($jt, 'board director') || str_contains($jt, 'trustee') || $jt === 'board of directors') {
        return 'Board of Directors';
    }

    // 2. Audit Committee
    if (str_contains($jt, 'audit committee') || str_contains($jt, 'internal audit') || str_contains($jt, 'auditor') || str_contains($jt, 'audit officer') || str_contains($jt, 'audit chair')) {
        return 'Audit Committee';
    }

    // 3. Division VP / Vice President (Check before President to prevent 'Vice President' matching 'President')
    if (str_contains($jt, 'division vp') || str_contains($jt, 'divisional vp') || str_contains($jt, 'executive vice president') || str_contains($jt, 'vice president') || preg_match('/\bvp\b/', $jt) || preg_match('/\bevp\b/', $jt) || preg_match('/\bavp\b/', $jt)) {
        return 'Division VP';
    }

    // 4. President & CEO
    if (str_contains($jt, 'president') || str_contains($jt, 'chief executive') || preg_match('/\bceo\b/', $jt) || preg_match('/\bcoo\b/', $jt) || str_contains($jt, 'chief operating')) {
        return 'President';
    }

    return null;
}

/**
 * Automatically link an employee to the evaluation_governance_approvers table
 * if their job title matches a corporate governance role.
 * Links by employee_id, and associates their login user_id ONLY IF an active account has been provisioned by Admin.
 * NOTE: User accounts are NEVER automatically created here; creating accounts is strictly the Admin's job.
 */
function autoDetectAndLinkGovernanceApprover($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) return false;

    ensureOrganizationEvaluationPackageSchema($conn);

    $e_stmt = $conn->prepare("SELECT employee_id, job_title, department_id, is_active FROM employees WHERE employee_id = ? LIMIT 1");
    $e_stmt->bind_param('i', $employee_id);
    $e_stmt->execute();
    $emp = $e_stmt->get_result()->fetch_assoc();
    $e_stmt->close();

    if (!$emp || (int)$emp['is_active'] !== 1) return false;

    $gov_type = autoDetectGovernanceRoleFromJobTitle($emp['job_title'] ?? '');
    if (!$gov_type) return false;

    // Corporate governance officials are intentionally manual-only.
    // They must not be auto-assigned from employee titles.
    if (in_array($gov_type, ['President', 'Audit Committee', 'Board of Directors'], true)) {
        return false;
    }

    // Check if an active user account was already provisioned by the Administrator (DO NOT auto-create)
    $u_stmt = $conn->prepare("SELECT user_id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL ORDER BY (role != 'Employee') DESC LIMIT 1");
    $u_stmt->bind_param('i', $employee_id);
    $u_stmt->execute();
    $user_row = $u_stmt->get_result()->fetch_assoc();
    $u_stmt->close();

    $user_id = $user_row ? (int)$user_row['user_id'] : null;
    $dept_id = ($gov_type === 'Division VP' && !empty($emp['department_id'])) ? (int)$emp['department_id'] : null;

    // Deactivate previous approver for this slot
    if ($dept_id === null) {
        $deact = $conn->prepare("UPDATE evaluation_governance_approvers SET is_active = 0 WHERE governance_type = ? AND department_id IS NULL");
        $deact->bind_param('s', $gov_type);
        $deact->execute();
        $deact->close();

        $stmt = $conn->prepare("INSERT INTO evaluation_governance_approvers (governance_type, department_id, employee_id, user_id, is_active)
            VALUES (?, NULL, ?, ?, 1)
            ON DUPLICATE KEY UPDATE employee_id = VALUES(employee_id), user_id = VALUES(user_id), is_active = 1");
        $stmt->bind_param('sii', $gov_type, $employee_id, $user_id);
    } else {
        $deact = $conn->prepare("UPDATE evaluation_governance_approvers SET is_active = 0 WHERE governance_type = ? AND department_id = ?");
        $deact->bind_param('si', $gov_type, $dept_id);
        $deact->execute();
        $deact->close();

        $stmt = $conn->prepare("INSERT INTO evaluation_governance_approvers (governance_type, department_id, employee_id, user_id, is_active)
            VALUES (?, ?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE employee_id = VALUES(employee_id), user_id = VALUES(user_id), is_active = 1");
        $stmt->bind_param('siii', $gov_type, $dept_id, $employee_id, $user_id);
    }
    $stmt->execute();
    $stmt->close();

    syncPendingOrganizationPackageGovernanceApprovers($conn);
    return true;
}

/**
 * Scan all active employees in the system and auto-link any matching governance job titles.
 * Returns count of linked governance approvers.
 */
function autoDetectAndSyncAllGovernanceApprovers($conn)
{
    ensureOrganizationEvaluationPackageSchema($conn);

    $employees = $conn->query("SELECT e.employee_id, e.job_title, e.department_id 
        FROM employees e 
        WHERE e.is_active = 1 AND e.deleted_at IS NULL 
        ORDER BY e.employee_id")->fetch_all(MYSQLI_ASSOC);
    if (empty($employees)) return 0;

    $linked_count = 0;
    foreach ($employees as $emp) {
        $eid = (int)$emp['employee_id'];
        if (autoDetectAndLinkGovernanceApprover($conn, $eid)) {
            $linked_count++;
        }
    }

    // Corporate governance officials remain manual-only.
    // The company-wide slots (President, Audit Committee, Board of Directors)
    // are deliberately excluded from automated sync.

    syncPendingOrganizationPackageGovernanceApprovers($conn);
    return $linked_count;
}

/**
 * Map a route step to the package status shown while that step is active.
 */
function getOrganizationPackageStatusForStep(array $step)
{
    $type = $step['step_type'] ?? '';
    $label = $step['step_label'] ?? '';
    if ($type === 'Consolidation') {
        return 'Pending Consolidation';
    }
    if ($type === 'Governance') {
        if (stripos($label, 'Audit') !== false) {
            return 'Pending Audit Approval';
        }
        // Division VP and President steps are shown as Pending Review
        if (stripos($label, 'Board') !== false) {
            return 'Pending Board Approval';
        }
        return 'Pending Review';
    }
    return 'Pending Review';
}

/**
 * Verify whether the next consolidator/reviewer in the evaluation package route
 * exists and is assigned with an active user account.
 *
 * @param mysqli $conn
 * @param int $package_id
 * @param int $current_step_order
 * @return array ['ok' => bool, 'message' => string]
 */
function checkNextPackageStepIsAssigned($conn, $package_id, $current_step_order)
{
    $package_id = (int) $package_id;
    $current_step_order = (int) $current_step_order;
    if ($package_id <= 0 || $current_step_order <= 0) {
        return ['ok' => false, 'message' => 'Invalid evaluation review or step identifier.'];
    }

    // 1. Sync & ensure governance steps are appended/updated
    ensureOrganizationPackageGovernanceSteps($conn, $package_id);

    // 2. Fetch package details
    $pkg_stmt = $conn->prepare("SELECT p.department_id, d.department_name, p.status, p.evaluation_type
        FROM evaluation_packages p 
        LEFT JOIN departments d ON d.department_id = p.department_id 
        WHERE p.package_id = ? LIMIT 1");
    $pkg_stmt->bind_param('i', $package_id);
    $pkg_stmt->execute();
    $pkg = $pkg_stmt->get_result()->fetch_assoc();
    $pkg_stmt->close();

    if (!$pkg) {
        return ['ok' => false, 'message' => 'Evaluation review not found.'];
    }

    $dept_name = $pkg['department_name'] ?? 'Department';
    $dept_id   = (int)($pkg['department_id'] ?? 0);

    // 3. Fetch current step
    $curr_stmt = $conn->prepare("SELECT package_route_step_id, step_order, reviewer_user_id, reviewer_employee_id, step_label, step_type, action_status 
        FROM evaluation_package_route_steps 
        WHERE package_id = ? AND step_order = ? LIMIT 1");
    $curr_stmt->bind_param('ii', $package_id, $current_step_order);
    $curr_stmt->execute();
    $current_step = $curr_stmt->get_result()->fetch_assoc();
    $curr_stmt->close();

    if (!$current_step) {
        return ['ok' => false, 'message' => 'Current evaluation review step could not be found.'];
    }

    // If current step is the Board of Directors, it's the final lock step — no next step needed.
    if ($current_step['step_type'] === 'Governance' && stripos($current_step['step_label'], 'Board') !== false) {
        return ['ok' => true, 'message' => ''];
    }
    if (in_array($pkg['evaluation_type'], ['Initial', 'Final'], true)) {
        $route_count_stmt = $conn->prepare('SELECT COUNT(*) AS total FROM evaluation_package_route_steps WHERE package_id = ?');
        $route_count_stmt->bind_param('i', $package_id);
        $route_count_stmt->execute();
        $route_count = (int)($route_count_stmt->get_result()->fetch_assoc()['total'] ?? 0);
        $route_count_stmt->close();
        if ((int)$current_step['step_order'] >= $route_count) {
            return ['ok' => true, 'message' => ''];
        }
    }

    // 4. Look for the next step row in evaluation_package_route_steps
    $next_order = $current_step_order + 1;
    $next_stmt = $conn->prepare("SELECT package_route_step_id, step_order, reviewer_user_id, reviewer_employee_id, step_label, step_type, eligible_role, eligible_rank_category_id
        FROM evaluation_package_route_steps 
        WHERE package_id = ? AND step_order = ? LIMIT 1");
    $next_stmt->bind_param('ii', $package_id, $next_order);
    $next_stmt->execute();
    $next_step = $next_stmt->get_result()->fetch_assoc();
    $next_stmt->close();

    if ($next_step) {
        // Step exists: verify that an active reviewer is assigned
        $has_reviewer = false;
        if (!empty($next_step['eligible_role'])) {
            $role_stmt = $conn->prepare("SELECT u.user_id FROM users u
                JOIN employees e ON e.employee_id = u.employee_id
                WHERE u.role = ? AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0
                  AND e.is_active = 1 AND e.deleted_at IS NULL
                LIMIT 1");
            $role_stmt->bind_param('s', $next_step['eligible_role']);
            $role_stmt->execute();
            $has_reviewer = (bool) $role_stmt->get_result()->fetch_assoc();
            $role_stmt->close();
        }
        if (!$has_reviewer && !empty($next_step['eligible_rank_category_id'])) {
            $rank_stmt = $conn->prepare("SELECT 1 FROM evaluation_packages ep
                JOIN employees e ON e.department_id = ep.department_id
                    AND e.rank_category_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL
                JOIN users u ON u.employee_id = e.employee_id AND u.role = 'Employee'
                    AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0 AND u.deleted_at IS NULL
                WHERE ep.package_id = ? LIMIT 1");
            $rank_stmt->bind_param('ii', $next_step['eligible_rank_category_id'], $package_id);
            $rank_stmt->execute();
            $has_reviewer = (bool) $rank_stmt->get_result()->fetch_assoc();
            $rank_stmt->close();
        }
        if (!empty($next_step['reviewer_user_id'])) {
            $u_stmt = $conn->prepare("SELECT u.user_id FROM users u 
                LEFT JOIN employees e ON e.employee_id = u.employee_id 
                WHERE u.user_id = ? AND u.is_active = 1 AND (e.is_active = 1 OR e.employee_id IS NULL) LIMIT 1");
            $u_stmt->bind_param('i', $next_step['reviewer_user_id']);
            $u_stmt->execute();
            $has_reviewer = (bool) $u_stmt->get_result()->fetch_assoc();
            $u_stmt->close();
        }
        if (!$has_reviewer && !empty($next_step['reviewer_employee_id'])) {
            $e_stmt = $conn->prepare("SELECT u.user_id FROM users u 
                JOIN employees e ON e.employee_id = u.employee_id 
                WHERE e.employee_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL AND u.is_active = 1 LIMIT 1");
            $e_stmt->bind_param('i', $next_step['reviewer_employee_id']);
            $e_stmt->execute();
            $has_reviewer = (bool) $e_stmt->get_result()->fetch_assoc();
            $e_stmt->close();
        }

        if ($has_reviewer) {
            return ['ok' => true, 'message' => ''];
        }

        // Has step, but no valid reviewer assigned
        $label = $next_step['step_label'];
        if ($next_step['step_type'] === 'Governance') {
            if (stripos($label, 'Division VP') !== false) {
                return [
                    'ok' => false,
                    'message' => "Cannot forward evaluation review: The next consolidator (<strong>Division VP</strong> for <strong>" . htmlspecialchars($dept_name) . "</strong>) is not assigned or has no active account. Please contact an administrator."
                ];
            } elseif (stripos($label, 'President') !== false) {
                return [
                    'ok' => false,
                    'message' => "Cannot forward evaluation review: The next consolidator (<strong>President &amp; CEO</strong>) is not assigned or has no active account. Please contact an administrator."
                ];
            } elseif (stripos($label, 'Audit') !== false) {
                return [
                    'ok' => false,
                    'message' => "Cannot forward evaluation review: The next consolidator (<strong>Audit Committee</strong>) is not assigned or has no active account. Please contact an administrator."
                ];
            } elseif (stripos($label, 'Board') !== false) {
                return [
                    'ok' => false,
                    'message' => "Cannot forward evaluation review: The next consolidator (<strong>Board of Directors</strong>) is not assigned or has no active account. Please contact an administrator."
                ];
            }
        }

        return [
            'ok' => false,
            'message' => "Cannot forward evaluation review: The next reviewer for <strong>" . htmlspecialchars($label) . "</strong> is not assigned or does not have an active user account."
        ];
    }

    // Next step row does NOT exist in evaluation_package_route_steps.
    // Determine which governance role is missing next in line:
    // Flow: [Division VP (if applicable)] -> President & CEO -> [Audit Committee] -> Board of Directors (Final Lock)
    
    $has_vp_step = (bool) $conn->query("SELECT package_route_step_id FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%Division VP%' LIMIT 1")->fetch_assoc();
    $has_pres_step = (bool) $conn->query("SELECT package_route_step_id FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%President%' LIMIT 1")->fetch_assoc();
    $has_board_step = (bool) $conn->query("SELECT package_route_step_id FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%Board%' LIMIT 1")->fetch_assoc();

    $div_vp_official = getDepartmentDesignatedOfficial($conn, 'Division VP', $dept_id);
    $pres_official   = getDepartmentDesignatedOfficial($conn, 'President');
    $board_official  = getDepartmentDesignatedOfficial($conn, 'Board of Directors');

    // Check if the department has a Division VP role/position defined
    $dept_has_vp_position = false;
    if ($dept_id > 0) {
        $vp_pos_check = $conn->query("SELECT job_title_id FROM job_titles WHERE department_id = $dept_id AND (job_title LIKE '%VP%' OR job_title LIKE '%Vice President%') AND is_active = 1 LIMIT 1");
        if ($vp_pos_check && $vp_pos_check->fetch_assoc()) {
            $dept_has_vp_position = true;
        } else {
            $vp_emp_check = $conn->query("SELECT employee_id FROM employees WHERE department_id = $dept_id AND (job_title LIKE '%VP%' OR job_title LIKE '%Vice President%') AND is_active = 1 AND deleted_at IS NULL LIMIT 1");
            if ($vp_emp_check && $vp_emp_check->fetch_assoc()) {
                $dept_has_vp_position = true;
            }
        }
    }

    if (!$has_vp_step && $dept_has_vp_position && !$div_vp_official) {
        return [
            'ok' => false,
            'message' => "Cannot forward evaluation review: The next consolidator (<strong>Division VP</strong> for <strong>" . htmlspecialchars($dept_name) . "</strong>) has not been assigned yet. Please contact an administrator."
        ];
    }

    if (!$has_pres_step && !$pres_official) {
        return [
            'ok' => false,
            'message' => "Cannot forward evaluation review: The next consolidator (<strong>President &amp; CEO</strong>) has not been assigned yet. Please contact an administrator."
        ];
    }

    if (!$has_board_step && !$board_official) {
        return [
            'ok' => false,
            'message' => "Cannot forward evaluation review: The final sign-off authority (<strong>Board of Directors</strong>) has not been assigned yet. Please contact an administrator."
        ];
    }

    return [
        'ok' => false,
        'message' => "Cannot forward evaluation review: The next review stage has not been configured yet. Please contact an administrator."
    ];
}

function isOrganizationPackageLocked($conn, $package_id)
{
    $package_id = (int) $package_id;
    if ($package_id <= 0) {
        return false;
    }
    $stmt = $conn->prepare("SELECT status FROM evaluation_packages WHERE package_id = ? LIMIT 1");
    $stmt->bind_param('i', $package_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return ($row['status'] ?? '') === 'Approved and Applied';
}

/** SQL fragment: current user owns a route step via user_id or shared employee_id (HRIS + portal dual login). */
function organizationPackageReviewerMatchSql($alias = 'rs')
{
    return "({$alias}.reviewer_user_id = ? OR ({$alias}.reviewer_employee_id IS NOT NULL AND {$alias}.reviewer_employee_id = (SELECT employee_id FROM users WHERE user_id = ? LIMIT 1)))";
}

function getEvaluationOverrideActor($conn, $user_id)
{
    $stmt = $conn->prepare('SELECT u.full_name, u.role, e.rank_category_id
        FROM users u LEFT JOIN employees e ON e.employee_id = u.employee_id
        WHERE u.user_id = ? LIMIT 1');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $actor = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    $role = (string)($actor['role'] ?? '');
    $rank = (int)($actor['rank_category_id'] ?? 0);
    if ($role === 'HR Manager') return ['name' => $actor['full_name'], 'label' => 'HR Manager Override', 'short' => 'Mgr Override'];
    if ($role === 'HR Supervisor') return ['name' => $actor['full_name'], 'label' => 'HR Supervisor Override', 'short' => 'Sup Override'];
    if ($role === 'Employee' && $rank === 3) return ['name' => $actor['full_name'], 'label' => 'Department Manager Override', 'short' => 'Mgr Override'];
    if ($role === 'Employee' && $rank === 4) return ['name' => $actor['full_name'], 'label' => 'Department Supervisor Override', 'short' => 'Sup Override'];
    return ['name' => $actor['full_name'] ?? 'Reviewer', 'label' => 'Reviewer Override', 'short' => 'Reviewer Override'];
}

function getOrganizationPackageReviewerDisplayName($conn, $user_id = 0, $employee_id = 0)
{
    $user_id = (int) $user_id;
    $employee_id = (int) $employee_id;
    if ($employee_id > 0) {
        $stmt = $conn->prepare("SELECT TRIM(CONCAT_WS(' ', first_name, last_name)) AS full_name, job_title FROM employees WHERE employee_id = ? LIMIT 1");
        $stmt->bind_param('i', $employee_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && trim((string) $row['full_name']) !== '') {
            $title = trim((string) ($row['job_title'] ?? ''));
            return $title !== '' ? $row['full_name'] . ' (' . $title . ')' : $row['full_name'];
        }
    }
    if ($user_id > 0) {
        $stmt = $conn->prepare('SELECT full_name FROM users WHERE user_id = ? LIMIT 1');
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!empty($row['full_name'])) {
            return $row['full_name'];
        }
    }
    return 'the next reviewer';
}

function notifyUsersForEmployee($conn, $employee_id, $title, $message, $link)
{
    $employee_id = (int) $employee_id;
    if ($employee_id <= 0) {
        return 0;
    }
    $stmt = $conn->prepare('SELECT user_id FROM users WHERE employee_id = ? AND is_active = 1');
    $stmt->bind_param('i', $employee_id);
    $stmt->execute();
    $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($users as $user) {
        createNotification($conn, (int) $user['user_id'], $title, $message, $link);
    }
    return count($users);
}

function notifyOrganizationPackageStepAssignees($conn, $package_id, $step_order, $title, $message, $dedupe_recent = false)
{
    $package_id = (int) $package_id;
    $step_order = (int) $step_order;
    $stmt = $conn->prepare('SELECT rs.reviewer_user_id, rs.reviewer_employee_id, rs.eligible_role, rs.eligible_rank_category_id, rs.claimed_at, ep.department_id, ep.evaluation_type
        FROM evaluation_package_route_steps rs JOIN evaluation_packages ep ON ep.package_id = rs.package_id
        WHERE rs.package_id = ? AND rs.step_order = ? LIMIT 1');
    $stmt->bind_param('ii', $package_id, $step_order);
    $stmt->execute();
    $step = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$step) {
        return 0;
    }
    $link = BASE_URL . '/employee/team-evaluation-packages.php?category=' . (in_array($step['evaluation_type'] ?? '', ['Initial','Final'], true) ? 'probationary' : 'regular');
    $notified_users = [];
    $notify = static function ($user_id) use ($conn, $title, $message, $link, $dedupe_recent) {
        $user_id = (int)$user_id;
        if ($user_id <= 0) return;
        if ($dedupe_recent) {
            // Route repair can run on every visit to Performance Evaluation.
            // Suppress repeat notices for the same event for 24 hours, even
            // when the employee has already read the first one.
            $existing = $conn->prepare('SELECT notification_id FROM notifications
                WHERE user_id = ? AND title = ? AND message = ? AND link <=> ?
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                LIMIT 1');
            $existing->bind_param('isss', $user_id, $title, $message, $link);
            $existing->execute();
            $already_notified = (bool)$existing->get_result()->fetch_assoc();
            $existing->close();
            if ($already_notified) return;
        }
        if ($title === 'Probationary Evaluation Ready for Review') {
            refreshProbationaryReviewNotification($conn, $user_id, $link);
        } else {
            createNotification($conn, $user_id, $title, $message, $link);
        }
    };
    if (!empty($step['eligible_role']) && empty($step['claimed_at'])) {
        $eligible_stmt = $conn->prepare("SELECT DISTINCT u.user_id
            FROM users u
            JOIN employees e ON e.employee_id = u.employee_id
            WHERE u.role = ? AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0
              AND e.is_active = 1 AND e.deleted_at IS NULL");
        $eligible_stmt->bind_param('s', $step['eligible_role']);
        $eligible_stmt->execute();
        $eligible_users = $eligible_stmt->get_result();
        while ($eligible_user = $eligible_users->fetch_assoc()) {
            $eligible_user_id = (int) $eligible_user['user_id'];
            $notify($eligible_user_id);
            $notified_users[$eligible_user_id] = true;
        }
        $eligible_stmt->close();
        return count($notified_users);
    }
    if (!empty($step['eligible_rank_category_id']) && empty($step['claimed_at'])) {
        $shared_probationary = in_array($step['evaluation_type'] ?? '', ['Initial', 'Final'], true)
            && $step_order === 1 && (int)$step['eligible_rank_category_id'] === 4
            && $conn->query("SELECT 1 FROM evaluation_package_members pm
                JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
                JOIN employees target ON target.employee_id = ev.employee_id
                WHERE pm.package_id = $package_id AND target.rank_category_id = 5 LIMIT 1")->fetch_assoc();
        $eligible_stmt = $conn->prepare("SELECT DISTINCT u.user_id
            FROM users u JOIN employees e ON e.employee_id = u.employee_id
            WHERE u.role = 'Employee' AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0
              AND u.deleted_at IS NULL AND e.department_id = ? AND " . ($shared_probationary
                ? 'e.rank_category_id IN (3, 4)' : 'e.rank_category_id = ?') . "
              AND e.employment_status = 'Regular' AND e.is_active = 1 AND e.deleted_at IS NULL");
        if ($shared_probationary) {
            $eligible_stmt->bind_param('i', $step['department_id']);
        } else {
            $eligible_stmt->bind_param('ii', $step['department_id'], $step['eligible_rank_category_id']);
        }
        $eligible_stmt->execute();
        $eligible_users = $eligible_stmt->get_result();
        while ($eligible_user = $eligible_users->fetch_assoc()) {
            $eligible_user_id = (int) $eligible_user['user_id'];
            $notify($eligible_user_id);
            $notified_users[$eligible_user_id] = true;
        }
        $eligible_stmt->close();
        return count($notified_users);
    }
    if (!empty($step['reviewer_employee_id'])) {
        $u_stmt = $conn->prepare('SELECT user_id FROM users WHERE employee_id = ? AND is_active = 1');
        $u_stmt->bind_param('i', $step['reviewer_employee_id']);
        $u_stmt->execute();
        $u_res = $u_stmt->get_result();
        while ($u_row = $u_res->fetch_assoc()) {
            $uid = (int)$u_row['user_id'];
            $notify($uid);
            $notified_users[$uid] = true;
        }
        $u_stmt->close();
    }
    if (!empty($step['reviewer_user_id']) && !isset($notified_users[(int)$step['reviewer_user_id']])) {
        $notify((int)$step['reviewer_user_id']);
        $notified_users[(int)$step['reviewer_user_id']] = true;
    }
    return count($notified_users);
}

function getOrganizationPackagePipelineLabel($conn, $package_id)
{
    $package_id = (int) $package_id;
    $stmt = $conn->prepare("SELECT ep.status, ep.evaluation_type, ep.current_step_order, rs.step_label, rs.step_type, rs.action_status, rs.reviewer_user_id, rs.reviewer_employee_id, rs.eligible_role, rs.eligible_rank_category_id, rs.claimed_at
        FROM evaluation_packages ep
        LEFT JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
            AND rs.step_order = ep.current_step_order
        WHERE ep.package_id = ?
        LIMIT 1");
    $stmt->bind_param('i', $package_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return 'Unknown';
    }
    if (($row['status'] ?? '') === 'Approved and Applied') {
        return 'Approved & Locked';
    }
    if (($row['status'] ?? '') === 'Pending Self-Ratings' || empty($row['current_step_order'])) {
        $s1_stmt = $conn->prepare("SELECT reviewer_user_id, reviewer_employee_id, step_label, eligible_role, eligible_rank_category_id, claimed_at FROM evaluation_package_route_steps WHERE package_id = ? AND step_order = 1 LIMIT 1");
        $s1_stmt->bind_param('i', $package_id);
        $s1_stmt->execute();
        $s1 = $s1_stmt->get_result()->fetch_assoc();
        $s1_stmt->close();
        $s1_name = '';
        if ($s1) {
            if (empty($s1['claimed_at']) && !empty($s1['eligible_role'])) {
                $s1_name = $s1['eligible_role'];
            } elseif (empty($s1['claimed_at']) && !empty($s1['eligible_rank_category_id'])) {
                $s1_name = in_array($row['evaluation_type'] ?? '', ['Initial', 'Final'], true)
                    && (int)$s1['eligible_rank_category_id'] === 4
                    ? 'Department Manager or Supervisor'
                    : ((int)$s1['eligible_rank_category_id'] === 4 ? 'Department Supervisor' : 'Department Manager');
            } else {
                $s1_name = getOrganizationPackageReviewerDisplayName($conn, (int)($s1['reviewer_user_id'] ?? 0), (int)($s1['reviewer_employee_id'] ?? 0));
            }
        }
        return 'Waiting for team self-ratings' . ($s1_name ? ' (Consolidator: ' . $s1_name . ')' : '');
    }
    if (($row['status'] ?? '') === 'Returned') {
        $name = getOrganizationPackageReviewerDisplayName($conn, (int) ($row['reviewer_user_id'] ?? 0), (int) ($row['reviewer_employee_id'] ?? 0));
        return 'Returned for revision — ' . $name;
    }
    if (empty($row['claimed_at']) && !empty($row['eligible_role'])) {
        return 'Pending ' . $row['step_label'] . ' — Available to ' . $row['eligible_role'];
    }
    if (empty($row['claimed_at']) && !empty($row['eligible_rank_category_id'])) {
        $group_name = in_array($row['evaluation_type'] ?? '', ['Initial', 'Final'], true)
            && (int)$row['eligible_rank_category_id'] === 4
            ? 'Department Managers or Supervisors'
            : ((int)$row['eligible_rank_category_id'] === 4 ? 'Department Supervisors' : 'Department Managers');
        return 'Pending ' . $row['step_label'] . ' — Available to ' . $group_name;
    }
    $name = getOrganizationPackageReviewerDisplayName($conn, (int) ($row['reviewer_user_id'] ?? 0), (int) ($row['reviewer_employee_id'] ?? 0));
    $label = trim((string) ($row['step_label'] ?? 'Review'));
    return 'Pending ' . $label . ' — ' . $name;
}

function renderOrganizationPipelineBadge($conn, $package_id, $extra_classes = '', $evaluation_id = 0)
{
    $package_id = (int) $package_id;
    if ($package_id <= 0) return '';

    if ($evaluation_id > 0) {
        $m_stmt = $conn->prepare("SELECT member_status FROM evaluation_package_members WHERE package_id = ? AND evaluation_id = ? LIMIT 1");
        if ($m_stmt) {
            $m_stmt->bind_param('ii', $package_id, $evaluation_id);
            $m_stmt->execute();
            $m_row = $m_stmt->get_result()->fetch_assoc();
            $m_stmt->close();
            $m_status = $m_row['member_status'] ?? 'Normal';
            if ($m_status === 'Pending Supervisor Catchup') {
                return '<span class="pipeline-badge pipeline-badge--waiting ' . e($extra_classes) . '"><i class="fas fa-user-clock me-1"></i>Pending Supervisor Catch-Up Review</span>';
            }
            if ($m_status === 'Pending HR Catchup') {
                return '<span class="pipeline-badge pipeline-badge--pending ' . e($extra_classes) . '"><i class="fas fa-user-shield me-1"></i>Pending HR Catch-Up Review</span>';
            }
            if ($m_status === 'Catchup Endorsed') {
                return '<span class="pipeline-badge pipeline-badge--approved ' . e($extra_classes) . '"><i class="fas fa-check-circle me-1"></i>Catch-Up Endorsed</span>';
            }
        }
    }

    $stmt = $conn->prepare("SELECT ep.status, ep.current_step_order, rs.step_label, rs.step_type, rs.action_status, rs.reviewer_user_id, rs.reviewer_employee_id
        FROM evaluation_packages ep
        LEFT JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
            AND rs.step_order = ep.current_step_order
        WHERE ep.package_id = ?
        LIMIT 1");
    $stmt->bind_param('i', $package_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return '';
    
    $status = $row['status'] ?? '';
    if ($status === 'Approved and Applied') {
        return '<span class="pipeline-badge pipeline-badge--approved ' . e($extra_classes) . '"><i class="fas fa-check-circle me-1"></i>Approved</span>';
    }
    if ($status === 'Pending Self-Ratings' || empty($row['current_step_order'])) {
        $s1_stmt = $conn->prepare("SELECT reviewer_user_id, reviewer_employee_id, step_label FROM evaluation_package_route_steps WHERE package_id = ? AND step_order = 1 LIMIT 1");
        $s1_stmt->bind_param('i', $package_id);
        $s1_stmt->execute();
        $s1 = $s1_stmt->get_result()->fetch_assoc();
        $s1_stmt->close();
        $s1_name = $s1 ? getOrganizationPackageReviewerDisplayName($conn, (int)($s1['reviewer_user_id'] ?? 0), (int)($s1['reviewer_employee_id'] ?? 0)) : '';
        return '<span class="pipeline-badge pipeline-badge--waiting ' . e($extra_classes) . '"><i class="fas fa-user-clock me-1"></i>Waiting for team self-ratings' . ($s1_name ? ' <span class="pipeline-reviewer">(' . e($s1_name) . ')</span>' : '') . '</span>';
    }
    if ($status === 'Returned') {
        $name = getOrganizationPackageReviewerDisplayName($conn, (int) ($row['reviewer_user_id'] ?? 0), (int) ($row['reviewer_employee_id'] ?? 0));
        return '<span class="pipeline-badge pipeline-badge--returned ' . e($extra_classes) . '"><i class="fas fa-undo me-1"></i>Returned for Revision &mdash; ' . e($name) . '</span>';
    }
    $name = getOrganizationPackageReviewerDisplayName($conn, (int) ($row['reviewer_user_id'] ?? 0), (int) ($row['reviewer_employee_id'] ?? 0));
    $label = trim((string) ($row['step_label'] ?? 'Review'));
    return '<span class="pipeline-badge pipeline-badge--pending ' . e($extra_classes) . '"><i class="fas fa-hourglass-half me-1"></i>Pending ' . e($label) . ' &mdash; <strong>' . e($name) . '</strong></span>';
}

function renderOrganizationPackageAuditTrail($conn, $package_id)
{
    $package_id = (int) $package_id;
    if ($package_id <= 0) return '';

    $audit_stmt = $conn->prepare("SELECT pa.*,
            u.full_name, u.role, u.username,
            emp.first_name, emp.last_name, emp.job_title
        FROM evaluation_package_audit pa
        LEFT JOIN users u ON u.user_id = pa.user_id
        LEFT JOIN employees emp ON emp.employee_id = u.employee_id
        WHERE pa.package_id = ?
        ORDER BY pa.created_at ASC, pa.package_audit_id ASC");
    $audit_stmt->bind_param('i', $package_id);
    $audit_stmt->execute();
    $audits = $audit_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $audit_stmt->close();

    if (empty($audits)) {
        return '<div class="package-audit-section mt-4 pt-3 border-top">
            <h3 class="h6 fw-bold text-uppercase text-muted mb-2" style="letter-spacing:0.5px;">
                <i class="fas fa-history text-primary me-1"></i> Evaluation Review Audit Trail &amp; Revision Log
            </h3>
            <p class="text-muted small mb-0"><i class="fas fa-info-circle me-1"></i>No audit records or score modifications logged for this evaluation review yet.</p>
        </div>';
    }

    $count_label = count($audits) . ' event' . (count($audits) === 1 ? '' : 's');
    $html = '<div class="package-audit-section mt-4 pt-3 border-top">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h3 class="h6 fw-bold text-uppercase text-muted mb-0" style="letter-spacing:0.5px;">
                <i class="fas fa-history text-primary me-1"></i> Evaluation Review Audit Trail &amp; Revision History
            </h3>
            <span class="badge bg-light text-secondary border">
                ' . $count_label . '
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle table-bordered mb-0 bg-white" style="font-size:0.88rem; border-color:#E2E8F0;">
                <thead style="background:#F8FAFC; color:#475569;">
                    <tr>
                        <th style="width: 170px;">Date &amp; Time</th>
                        <th style="width: 220px;">Official / Actor</th>
                        <th style="width: 180px;">Action</th>
                        <th>Details &amp; Alterations</th>
                    </tr>
                </thead>
                <tbody>';

    foreach ($audits as $a) {
        $time_formatted = date('M d, Y h:i A', strtotime($a['created_at']));
        $actor_name = !empty($a['full_name']) ? $a['full_name'] : (trim(($a['first_name'] ?? '') . ' ' . ($a['last_name'] ?? '')) ?: ($a['username'] ?? 'System / Automated'));
        $actor_role = !empty($a['job_title']) ? $a['job_title'] : ($a['role'] ?? 'Official');

        $action_badge = '';
        switch ($a['action']) {
            case 'MEMBER_SCORES_ADJUSTED':
                $action_badge = '<span class="badge" style="background:#FEF3C7; color:#92400E; border:1px solid #F59E0B;"><i class="fas fa-sliders-h me-1"></i>Score Adjusted</span>';
                break;
            case 'DEV_PLAN_UPDATED':
                $action_badge = '<span class="badge" style="background:#E0E7FF; color:#3730A3; border:1px solid #C7D2FE;"><i class="fas fa-clipboard-list me-1"></i>Dev Plan Updated</span>';
                break;
            case 'APPROVED':
                $action_badge = '<span class="badge" style="background:#DCFCE7; color:#065F46; border:1px solid #86EFAC;"><i class="fas fa-check-circle me-1"></i>Step Approved</span>';
                break;
            case 'RETURNED':
                $action_badge = '<span class="badge" style="background:#FEE2E2; color:#991B1B; border:1px solid #FCA5A5;"><i class="fas fa-undo me-1"></i>Returned for Revision</span>';
                break;
            case 'MEMBER_RETURNED':
                $action_badge = '<span class="badge" style="background:#FEE2E2; color:#991B1B; border:1px solid #FCA5A5;"><i class="fas fa-user-times me-1"></i>Member Returned</span>';
                break;
            case 'LOCKED_AND_APPLIED':
                $action_badge = '<span class="badge" style="background:#DBEAFE; color:#1E40AF; border:1px solid #93C5FD;"><i class="fas fa-lock me-1"></i>Board Approved &amp; Locked</span>';
                break;
            case 'CANCELLED':
                $action_badge = '<span class="badge bg-secondary"><i class="fas fa-ban me-1"></i>Review Removed</span>';
                break;
            case 'CREATED':
                $action_badge = '<span class="badge bg-light text-muted border"><i class="fas fa-plus-circle me-1"></i>Review Created</span>';
                break;
            default:
                $action_badge = '<span class="badge bg-light text-dark border">' . e($a['action']) . '</span>';
                break;
        }

        $remark_text = (string)($a['remarks'] ?? '');
        $details_html = '';

        if ($a['action'] === 'MEMBER_SCORES_ADJUSTED' && strpos($remark_text, '→') !== false) {
            $prefix = '';
            $changes_str = $remark_text;
            if (strpos($remark_text, ' — ') !== false) {
                list($prefix, $changes_str) = explode(' — ', $remark_text, 2);
            } elseif (strpos($remark_text, 'Adjusted ') === 0) {
                $changes_str = preg_replace('/^Adjusted\s+/', '', $remark_text);
            }
            
            $items = explode(';', $changes_str);
            $chips = [];
            foreach ($items as $item) {
                $item = trim($item);
                if (!$item) continue;
                if (strpos($item, '→') !== false && strpos($item, ':') !== false) {
                    list($crit_name, $vals) = explode(':', $item, 2);
                    list($old_v, $new_v) = explode('→', $vals, 2);
                    $chips[] = '<div class="d-inline-flex align-items-center me-2 mb-1 p-1 px-2 rounded border bg-light" style="font-size:0.83rem;">'
                        . '<strong class="me-1 text-dark">' . e(trim($crit_name)) . ':</strong> '
                        . '<span class="text-muted text-decoration-line-through me-1">' . e(trim($old_v)) . '</span>'
                        . '<i class="fas fa-arrow-right text-warning mx-1" style="font-size:0.75rem;"></i>'
                        . '<span class="fw-bold text-success">' . e(trim($new_v)) . '</span>'
                        . '</div>';
                } else {
                    $chips[] = '<span class="badge bg-light text-dark border me-1 mb-1">' . e($item) . '</span>';
                }
            }
            if ($prefix) {
                $details_html .= '<div class="fw-semibold text-primary mb-1"><i class="fas fa-user-edit me-1"></i>' . e($prefix) . '</div>';
            }
            $details_html .= '<div class="d-flex flex-wrap align-items-center">' . implode('', $chips) . '</div>';
        } else {
            $details_html = '<div class="text-dark">' . nl2br(e($remark_text)) . '</div>';
        }

        $html .= '<tr>
            <td class="text-muted small align-top tabular-nums">
                <i class="fas fa-clock text-secondary me-1"></i>' . $time_formatted . '
            </td>
            <td class="align-top">
                <div class="fw-bold text-dark"><i class="fas fa-user-tie text-secondary me-1"></i>' . e($actor_name) . '</div>
                <div class="text-muted" style="font-size:0.78rem;">' . e($actor_role) . '</div>
            </td>
            <td class="align-top">' . $action_badge . '</td>
            <td class="align-top">' . $details_html . '</td>
        </tr>';
    }

    $html .= '</tbody></table></div></div>';
    return $html;
}

function countPendingOrganizationPackagesForUser($conn, $user_id, $probationary_only = false)
{
    $user_id = (int) $user_id;
    if ($user_id <= 0 || !ensureOrganizationEvaluationPackageSchema($conn)) {
        return 0;
    }
    $match = organizationPackageReviewerMatchSql('rs');
    $type_filter = $probationary_only ? " AND ep.evaluation_type IN ('Initial', 'Final')" : '';
    $stmt = $conn->prepare("SELECT COUNT(DISTINCT ep.package_id) AS total
        FROM evaluation_packages ep
        JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
        WHERE ($match OR (rs.eligible_role = (SELECT role FROM users WHERE user_id = ? LIMIT 1)
                           AND rs.claimed_at IS NULL AND rs.action_status = 'Pending')
               OR ((rs.eligible_rank_category_id = (SELECT e.rank_category_id FROM users u
                       JOIN employees e ON e.employee_id = u.employee_id WHERE u.user_id = ? LIMIT 1)
                    OR (ep.evaluation_type IN ('Initial', 'Final') AND rs.step_order = 1
                        AND rs.eligible_rank_category_id = 4
                        AND (SELECT e.rank_category_id FROM users u JOIN employees e ON e.employee_id = u.employee_id WHERE u.user_id = ? LIMIT 1) IN (3, 4)
                        AND EXISTS (SELECT 1 FROM evaluation_package_members pm
                            JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
                            JOIN employees target ON target.employee_id = ev.employee_id
                            WHERE pm.package_id = ep.package_id AND target.rank_category_id = 5)))
                   AND ep.department_id = (SELECT e.department_id FROM users u
                       JOIN employees e ON e.employee_id = u.employee_id WHERE u.user_id = ? LIMIT 1)
                   AND (SELECT role FROM users WHERE user_id = ? LIMIT 1) = 'Employee'
                   AND (SELECT e.employment_status FROM users u
                       JOIN employees e ON e.employee_id = u.employee_id WHERE u.user_id = ? LIMIT 1) = 'Regular'
                   AND rs.claimed_at IS NULL AND rs.action_status = 'Pending')
               )
          AND (
              (rs.step_order = 1 AND rs.action_status IN ('Pending', 'Waiting'))
              OR (rs.step_order > 1 AND rs.action_status = 'Pending')
          )
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled') $type_filter");
    $stmt->bind_param('iiiiiiii', $user_id, $user_id, $user_id, $user_id, $user_id, $user_id, $user_id, $user_id);
    $stmt->execute();
    $total = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
    $stmt->close();
    return $total;
}

function isEvaluationInLockedOrganizationPackage($conn, $evaluation_id)
{
    $evaluation_id = (int) $evaluation_id;
    if ($evaluation_id <= 0 || !ensureOrganizationEvaluationPackageSchema($conn)) {
        return false;
    }
    $stmt = $conn->prepare("SELECT ep.status
        FROM evaluation_package_members pm
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        WHERE pm.evaluation_id = ? AND ep.status = 'Approved and Applied'
        LIMIT 1");
    $stmt->bind_param('i', $evaluation_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return !empty($row);
}

function createOrganizationPackageRoute($conn, $package_id, $consolidator_employee_id, $probationary_evaluation_id = 0)
{
    $package_id = (int) $package_id;
    $employee_id = (int) $consolidator_employee_id;
    $order = 1;
    $seen = [];
    $package_department_id = null;

    // Fetch the package department_id so we can pull the right Division VP.
    $pkg_stmt = $conn->prepare('SELECT department_id, evaluation_type, template_id FROM evaluation_packages WHERE package_id = ? LIMIT 1');
    $pkg_stmt->bind_param('i', $package_id);
    $pkg_stmt->execute();
    $pkg_row = $pkg_stmt->get_result()->fetch_assoc();
    $pkg_stmt->close();
    if ($pkg_row) $package_department_id = (int) $pkg_row['department_id'];

    // Probationary reviews are individual. HR reviewer level follows employee rank.
    // Keep every stage even when the position is vacant; the next-stage check
    // will hold the evaluation until an active reviewer is available.
    if (in_array($pkg_row['evaluation_type'] ?? '', ['Initial', 'Final'], true)) {
        $is_hr_probationary = isHumanResourcesPackageDepartment($conn, $package_department_id);
        $hr_employee_rank = 0;
        $hr_ceo_user_id = 0;
        $hr_ceo_employee_id = 0;
        if ($is_hr_probationary && (int)$probationary_evaluation_id > 0) {
            $rank_stmt = $conn->prepare("SELECT e.rank_category_id, et.created_by,
                    creator.role AS creator_role, creator_emp.rank_category_id AS creator_rank,
                    creator_emp.job_title AS creator_title, creator_emp.employee_id AS creator_employee_id
                FROM evaluations ev
                JOIN employees e ON e.employee_id = ev.employee_id
                JOIN evaluation_templates et ON et.template_id = ev.template_id
                LEFT JOIN users creator ON creator.user_id = et.created_by AND creator.is_active = 1 AND creator.deleted_at IS NULL
                LEFT JOIN employees creator_emp ON creator_emp.employee_id = creator.employee_id
                WHERE ev.evaluation_id = ? LIMIT 1");
            $rank_stmt->bind_param('i', $probationary_evaluation_id);
            $rank_stmt->execute();
            $rank_row = $rank_stmt->get_result()->fetch_assoc() ?: [];
            $rank_stmt->close();
            $hr_employee_rank = (int)($rank_row['rank_category_id'] ?? 0);
            $creator_is_ceo = ($rank_row['creator_role'] ?? '') === 'President and CEO'
                || ((int)($rank_row['creator_rank'] ?? 0) > 0
                    && (int)($rank_row['creator_rank'] ?? 0) <= 2
                    && preg_match('/president|chief executive officer|\bceo\b/i', (string)($rank_row['creator_title'] ?? '')));
            if ($hr_employee_rank === 3 && $creator_is_ceo) {
                $hr_ceo_user_id = (int)($rank_row['created_by'] ?? 0);
                $hr_ceo_employee_id = (int)($rank_row['creator_employee_id'] ?? 0);
            }
        }
        $employee_rank = 0;
        $direct_head_employee_id = 0;
        $direct_head_user_id = 0;
        $staff_manager_employee_id = 0;
        $staff_manager_user_id = 0;
        $template_creator_user_id = 0;
        $template_creator_employee_id = 0;
        $template_creator_role = '';
        if (!$is_hr_probationary && (int)$probationary_evaluation_id > 0) {
        $head_stmt = $conn->prepare("SELECT emp.rank_category_id, manager.employee_id, manager_user.user_id,
                    manager.rank_category_id AS manager_rank,
                    template_creator.user_id AS template_creator_user_id,
                    template_creator.employee_id AS template_creator_employee_id,
                    template_creator.role AS template_creator_role,
                    template_creator_employee.rank_category_id AS template_creator_rank,
                    template_creator_position.job_title AS template_creator_title
                FROM evaluations ev
                JOIN employees emp ON emp.employee_id = ev.employee_id
                LEFT JOIN employees manager ON manager.employee_id = COALESCE(
                    (SELECT direct_head.employee_id FROM employees direct_head
                     WHERE direct_head.employee_id = emp.reports_to
                       AND direct_head.employment_status = 'Regular' AND direct_head.is_active = 1 AND direct_head.deleted_at IS NULL LIMIT 1),
                    (SELECT fallback_head.employee_id FROM employees fallback_head
                     WHERE fallback_head.department_id = emp.department_id
                       AND fallback_head.rank_category_id < emp.rank_category_id
                       AND fallback_head.employment_status = 'Regular' AND fallback_head.is_active = 1 AND fallback_head.deleted_at IS NULL
                     ORDER BY fallback_head.rank_category_id, fallback_head.employee_id LIMIT 1))
                LEFT JOIN users manager_user ON manager_user.employee_id = manager.employee_id
                    AND manager_user.role = 'Employee' AND manager_user.is_active = 1
                    AND COALESCE(manager_user.account_hold, 0) = 0 AND manager_user.deleted_at IS NULL
                LEFT JOIN employees department_manager ON department_manager.employee_id = COALESCE(
                    (SELECT direct_manager.employee_id FROM employees direct_manager
                     WHERE direct_manager.employee_id = manager.reports_to AND direct_manager.rank_category_id = 3
                       AND direct_manager.employment_status = 'Regular' AND direct_manager.is_active = 1 AND direct_manager.deleted_at IS NULL LIMIT 1),
                    (SELECT MIN(fallback_manager.employee_id) FROM employees fallback_manager
                     WHERE fallback_manager.department_id = emp.department_id AND fallback_manager.rank_category_id = 3
                       AND fallback_manager.employment_status = 'Regular' AND fallback_manager.is_active = 1 AND fallback_manager.deleted_at IS NULL))
                    AND department_manager.rank_category_id = 3 AND department_manager.is_active = 1 AND department_manager.deleted_at IS NULL
                LEFT JOIN users department_manager_user ON department_manager_user.employee_id = department_manager.employee_id
                    AND department_manager_user.role = 'Employee' AND department_manager_user.is_active = 1
                    AND COALESCE(department_manager_user.account_hold, 0) = 0 AND department_manager_user.deleted_at IS NULL
                LEFT JOIN evaluation_templates et ON et.template_id = ev.template_id
                LEFT JOIN users template_creator ON template_creator.user_id = et.created_by
                    AND template_creator.is_active = 1 AND template_creator.deleted_at IS NULL
                LEFT JOIN employees template_creator_employee ON template_creator_employee.employee_id = template_creator.employee_id
                LEFT JOIN job_titles template_creator_position ON template_creator_position.job_title_id = template_creator_employee.job_title_id
                WHERE ev.evaluation_id = ? AND emp.department_id = ? LIMIT 1");
            $head_stmt->bind_param('ii', $probationary_evaluation_id, $package_department_id);
            $head_stmt->execute();
            $head = $head_stmt->get_result()->fetch_assoc();
            $head_stmt->close();
            $employee_rank = (int)($head['rank_category_id'] ?? 0);
            $direct_head_employee_id = (int)($head['employee_id'] ?? 0);
            $direct_head_user_id = (int)($head['user_id'] ?? 0);
            $manager_rank = (int)($head['manager_rank'] ?? 0);
            $template_creator_user_id = (int)($head['template_creator_user_id'] ?? 0);
            $template_creator_employee_id = (int)($head['template_creator_employee_id'] ?? 0);
            $template_creator_role = (string)($head['template_creator_role'] ?? '');
            $template_creator_is_ceo = $template_creator_role === 'President and CEO'
                || ((int)($head['template_creator_rank'] ?? 0) > 0 && (int)($head['template_creator_rank'] ?? 0) <= 2
                    && preg_match('/president|chief executive officer|\\bceo\\b/i', (string)($head['template_creator_title'] ?? '')));
        }
        if ($is_hr_probationary) {
            if ($hr_employee_rank === 5) {
                $steps = [['HR Supervisor - Final Review', 'HR Supervisor', null, 0, 0]];
            } elseif ($hr_employee_rank === 4) {
                $steps = [['HR Manager - Final Review', 'HR Manager', null, 0, 0]];
            } elseif ($hr_employee_rank === 3) {
                $steps = [['President and CEO - Final Review', $hr_ceo_user_id ? null : 'President and CEO', null,
                    $hr_ceo_employee_id, $hr_ceo_user_id]];
            } else {
                return;
            }
        } else {
            $steps = [['Department Supervisor — Immediate Head Review', null, $direct_head_employee_id ? null : 4, $direct_head_employee_id, $direct_head_user_id],
                ['Department Manager — Final Approval', null, 3, 0, 0]];
        }
        if (!$is_hr_probationary) {
            // Executive VPs use rank 2 in employee records even when their
            // configured job-title rank is 1; they still route to the CEO.
            if (!in_array($employee_rank, [1, 2, 3, 4, 5], true)) return;
            if ($template_creator_is_ceo && $employee_rank <= 3) {
                $steps = [['President and CEO - Immediate Head Review', null, null,
                    $template_creator_employee_id, $template_creator_user_id]];
            } elseif ($manager_rank >= 1 && $manager_rank < $employee_rank) {
                $steps = [['Immediate Head - Probationary Review', null, $manager_rank, 0, 0]];
            } else {
                $steps = [['President and CEO - Immediate Head Review', 'President and CEO', null, 0, 0]];
            }
            if ($employee_rank === 5 && (hasOrganizationPackageRankReviewer($conn, $package_department_id, 3)
                || hasOrganizationPackageRankReviewer($conn, $package_department_id, 4))) {
                $steps = [['Department Manager or Supervisor - Probationary Review', null, 4, 0, 0]];
            }
        }
        $insert = $conn->prepare("INSERT INTO evaluation_package_route_steps
            (package_id, step_order, reviewer_employee_id, reviewer_user_id, step_label, step_type, eligible_role, eligible_rank_category_id, action_status)
            VALUES (?, ?, NULLIF(?, 0), NULLIF(?, 0), ?, 'Review', ?, ?, 'Waiting')");
        foreach ($steps as $index => [$label, $role, $rank, $reviewer_employee_id, $reviewer_user_id]) {
            $step_order = $index + 1;
            $insert->bind_param('iiiissi', $package_id, $step_order, $reviewer_employee_id, $reviewer_user_id, $label, $role, $rank);
            $insert->execute();
        }
        $insert->close();
        return;
    }

    if ($package_department_id && isHumanResourcesPackageDepartment($conn, $package_department_id)) {
        $template_stmt = $conn->prepare('SELECT template_id, target_job_title_id FROM evaluation_templates WHERE template_id = (SELECT template_id FROM evaluation_packages WHERE package_id = ?) LIMIT 1');
        $template_stmt->bind_param('i', $package_id);
        $template_stmt->execute();
        $template = $template_stmt->get_result()->fetch_assoc();
        $template_stmt->close();
        $target_rank_stmt = $conn->prepare("SELECT MIN(jt.rank_category_id) AS target_rank
            FROM job_titles jt
            WHERE jt.is_active = 1 AND jt.department_id = ?
              AND (jt.job_title_id IN (SELECT etp.job_title_id FROM evaluation_template_positions etp WHERE etp.template_id = ?)
                   OR (NOT EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = ?)
                       AND jt.job_title_id = ?))");
        $template_id = (int)($template['template_id'] ?? 0);
        $legacy_target_position_id = (int)($template['target_job_title_id'] ?? 0);
        $target_rank_stmt->bind_param('iiii', $package_department_id, $template_id, $template_id, $legacy_target_position_id);
        $target_rank_stmt->execute();
        $target_rank = (int)($target_rank_stmt->get_result()->fetch_assoc()['target_rank'] ?? 0);
        $target_rank_stmt->close();

        $group_step = $conn->prepare("INSERT INTO evaluation_package_route_steps
            (package_id, step_order, step_label, step_type, eligible_role, action_status)
            VALUES (?, ?, ?, ?, ?, 'Waiting')");
        $role_stages = [];
        if ($target_rank >= 5) {
            $role_stages[] = [1, 'Team consolidation — HR Supervisor', 'Consolidation', 'HR Supervisor'];
            $role_stages[] = [2, 'Final HR review — HR Manager', 'Review', 'HR Manager'];
        } elseif ($target_rank === 4) {
            $role_stages[] = [1, 'HR Manager review — HR Manager', 'Review', 'HR Manager'];
        }
        foreach ($role_stages as [$step_order, $step_label, $step_type, $eligible_role]) {
            $group_step->bind_param('iisss', $package_id, $step_order, $step_label, $step_type, $eligible_role);
            $group_step->execute();
        }
        $group_step->close();

        // Governance remains configured independently of HR job-title ranks.
        $order = count($role_stages) + 1;
        $div_vp = getDepartmentDesignatedOfficial($conn, 'Division VP', $package_department_id);
        if ($div_vp) {
            $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Division VP', 'Division VP Review — ' . $div_vp['job_title'], $package_department_id);
        }
        $president_label = $target_rank === 3
            ? 'Manager Evaluation Review — President & CEO'
            : 'Executive Approval — President & CEO';
        $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'President', $president_label);
        $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Audit Committee', 'Audit Committee approval');
        appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Board of Directors', 'Board of Directors approval');
        return;
    }

    // Non-HR departments use Employee Portal accounts. Those accounts share
    // the generic "Employee" user role, so their reviewer group is based on
    // the department rank category (Supervisor = 4, Manager = 3), not title suffix.
    if ($package_department_id) {
        $has_supervisors = hasOrganizationPackageRankReviewer($conn, $package_department_id, 4);
        $has_managers = hasOrganizationPackageRankReviewer($conn, $package_department_id, 3);
        if ($has_supervisors || $has_managers) {
            $first_rank = $has_supervisors ? 4 : 3;
            $group_step = $conn->prepare("INSERT INTO evaluation_package_route_steps
                (package_id, step_order, step_label, step_type, eligible_rank_category_id, action_status)
                VALUES (?, ?, ?, ?, ?, 'Waiting')");
            $step_label = $first_rank === 4 ? 'Team consolidation — Department Supervisor' : 'Team consolidation — Department Manager';
            $step_type = 'Consolidation';
            $step_order = 1;
            $group_step->bind_param('iissi', $package_id, $step_order, $step_label, $step_type, $first_rank);
            $group_step->execute();
            $group_step->close();

            $order = 2;
            if ($has_supervisors && $has_managers) {
                $group_step = $conn->prepare("INSERT INTO evaluation_package_route_steps
                    (package_id, step_order, step_label, step_type, eligible_rank_category_id, action_status)
                    VALUES (?, ?, ?, ?, 3, 'Waiting')");
                $step_label = 'Final department review — Department Manager';
                $step_type = 'Review';
                $step_order = 2;
                $group_step->bind_param('iiss', $package_id, $step_order, $step_label, $step_type);
                $group_step->execute();
                $group_step->close();
                $order = 3;
            }

            $div_vp = getDepartmentDesignatedOfficial($conn, 'Division VP', $package_department_id);
            if ($div_vp) {
                $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Division VP', 'Division VP Review — ' . $div_vp['job_title'], $package_department_id);
            }
            $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'President', 'Executive Approval — President & CEO');
            $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Audit Committee', 'Audit Committee approval');
            appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Board of Directors', 'Board of Directors approval');
            return;
        }
    }

    // Track which employee_ids already appear in the internal chain so we don't
    // duplicate them if the designated VP also sits in the reports_to chain.
    $chain_employee_ids = [];

    while ($employee_id > 0 && !isset($seen[$employee_id]) && $order <= 12) {
        $seen[$employee_id] = true;
        $stmt = $conn->prepare("SELECT e.employee_id, e.reports_to, e.job_title, e.rank_category_id, e.department_id, u.user_id
            FROM employees e LEFT JOIN users u ON u.employee_id = e.employee_id AND u.is_active = 1
            WHERE e.employee_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL LIMIT 1");
        $stmt->bind_param('i', $employee_id);
        $stmt->execute();
        $person = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$person) break;

        $user_id = !empty($person['user_id']) ? (int) $person['user_id'] : 0;
        if ($user_id <= 0) {
            $u_stmt = $conn->prepare("SELECT user_id FROM users WHERE employee_id = ? AND is_active = 1 LIMIT 1");
            $u_stmt->bind_param('i', $employee_id);
            $u_stmt->execute();
            $u_row = $u_stmt->get_result()->fetch_assoc();
            $u_stmt->close();
            if ($u_row) $user_id = (int)$u_row['user_id'];
        }

        $type = $order === 1 ? 'Consolidation' : 'Review';
        $state = 'Waiting';
        $route = $conn->prepare('INSERT INTO evaluation_package_route_steps (package_id, step_order, reviewer_employee_id, reviewer_user_id, step_label, step_type, action_status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $label = $order === 1 ? 'Team consolidation — ' . $person['job_title'] : 'Review — ' . $person['job_title'];
        $route->bind_param('iiiisss', $package_id, $order, $employee_id, $user_id, $label, $type, $state);
        $route->execute();
        $route->close();
        $chain_employee_ids[] = $employee_id;

        $next_employee_id = !empty($person['reports_to']) ? (int) $person['reports_to'] : 0;
        if ($next_employee_id <= 0 && (int)$person['rank_category_id'] === 4) {
            $mgr = $conn->prepare("SELECT employee_id FROM employees WHERE department_id = ? AND rank_category_id = 3 AND is_active = 1 AND deleted_at IS NULL LIMIT 1");
            $mgr->bind_param('i', $person['department_id']);
            $mgr->execute();
            $mgr_row = $mgr->get_result()->fetch_assoc();
            $mgr->close();
            if ($mgr_row && (int)$mgr_row['employee_id'] !== $employee_id) {
                $next_employee_id = (int)$mgr_row['employee_id'];
            }
        }
        $employee_id = $next_employee_id;
        $order++;
    }

    // --- Division VP step (department-specific, from Evaluation Routing & Governance) ---
    // Only appended if: a Division VP is configured for this department AND
    // the VP is not already a step in the internal chain (avoids duplicates).
    if ($package_department_id) {
        $div_vp = getDepartmentDesignatedOfficial($conn, 'Division VP', $package_department_id);
        if ($div_vp) {
            $vp_employee_id = !empty($div_vp['employee_id']) ? (int) $div_vp['employee_id'] : null;
            $already_in_chain = $vp_employee_id && in_array($vp_employee_id, $chain_employee_ids, true);
            if (!$already_in_chain) {
                $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Division VP', 'Division VP Review — ' . $div_vp['job_title'], $package_department_id);
            }
        }
    }

    // --- President step (company-wide) ---
    $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'President', 'Executive Approval — President & CEO');

    // --- Audit Committee (optional, before Board) ---
    $order = appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Audit Committee', 'Audit Committee approval');

    // --- Board of Directors (Final lock & apply) ---
    appendOrganizationGovernanceRouteStep($conn, $package_id, $order, 'Board of Directors', 'Board of Directors approval');
}

/** Repair unapproved HR probationary routes created under the old two-reviewer rule. */
function syncOpenHrProbationaryRoutes($conn)
{
    $rows = $conn->query("SELECT ep.package_id, ev.evaluation_id, e.rank_category_id,
            COUNT(rs.package_route_step_id) AS step_count,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.eligible_role END) AS first_role,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.reviewer_user_id END) AS first_user_id,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.action_status END) AS first_status
        FROM evaluation_packages ep
        JOIN departments d ON d.department_id = ep.department_id AND d.department_name = 'Human Resources'
        JOIN evaluation_package_members pm ON pm.package_id = ep.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees e ON e.employee_id = ev.employee_id
        LEFT JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
        WHERE ep.evaluation_type IN ('Initial', 'Final')
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
          AND NOT EXISTS (SELECT 1 FROM evaluation_package_route_steps acted
              WHERE acted.package_id = ep.package_id AND acted.action_status = 'Approved')
        GROUP BY ep.package_id, ev.evaluation_id, e.rank_category_id");
    if (!$rows) return 0;
    $repaired = 0;
    while ($row = $rows->fetch_assoc()) {
        $rank = (int)$row['rank_category_id'];
        $expected_role = $rank === 5 ? 'HR Supervisor' : ($rank === 4 ? 'HR Manager' : 'President and CEO');
        if (!in_array($rank, [3, 4, 5], true)) continue;
        $valid = (int)$row['step_count'] === 1
            && ($row['first_role'] === $expected_role || ($rank === 3 && (int)$row['first_user_id'] > 0));
        if ($valid) continue;
        $package_id = (int)$row['package_id'];
        $was_pending = $row['first_status'] === 'Pending';
        $conn->begin_transaction();
        try {
            $delete = $conn->prepare('DELETE FROM evaluation_package_route_steps WHERE package_id = ?');
            $delete->bind_param('i', $package_id);
            $delete->execute();
            $delete->close();
            createOrganizationPackageRoute($conn, $package_id, 0, (int)$row['evaluation_id']);
            if ($was_pending) {
                $open = $conn->prepare("UPDATE evaluation_package_route_steps SET action_status = 'Pending' WHERE package_id = ? AND step_order = 1");
                $open->bind_param('i', $package_id);
                $open->execute();
                $open->close();
            }
            $clear = $conn->prepare('UPDATE evaluation_packages SET consolidator_employee_id = NULL WHERE package_id = ?');
            $clear->bind_param('i', $package_id);
            $clear->execute();
            $clear->close();
            $conn->commit();
            $repaired++;
        } catch (Throwable $error) {
            $conn->rollback();
            error_log('Unable to repair HR probationary route ' . $package_id . ': ' . $error->getMessage());
        }
    }
    $rows->close();
    return $repaired;
}

/** Bring unacted non-HR probationary packages onto the rank-specific reporting-line route. */
function syncOpenNonHrProbationaryRoutes($conn)
{
    $rows = $conn->query("SELECT ep.package_id, ep.evaluation_type, ev.evaluation_id, e.employee_id,
            e.rank_category_id, e.employee_code, ep.status AS package_status, ev.status AS evaluation_status,
            CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
            COALESCE(
                (SELECT direct_head.employee_id FROM employees direct_head
                 WHERE direct_head.employee_id = e.reports_to AND direct_head.rank_category_id < e.rank_category_id
                   AND direct_head.employment_status = 'Regular' AND direct_head.is_active = 1 AND direct_head.deleted_at IS NULL LIMIT 1),
                (SELECT fallback_head.employee_id FROM employees fallback_head
                 WHERE fallback_head.department_id = e.department_id AND fallback_head.rank_category_id < e.rank_category_id
                   AND fallback_head.employment_status = 'Regular' AND fallback_head.is_active = 1 AND fallback_head.deleted_at IS NULL
                 ORDER BY fallback_head.rank_category_id, fallback_head.employee_id LIMIT 1)
            ) AS expected_head_employee_id,
            COALESCE(
                (SELECT direct_head.rank_category_id FROM employees direct_head
                 WHERE direct_head.employee_id = e.reports_to AND direct_head.rank_category_id < e.rank_category_id
                   AND direct_head.employment_status = 'Regular' AND direct_head.is_active = 1 AND direct_head.deleted_at IS NULL LIMIT 1),
                (SELECT MIN(fallback_head.rank_category_id) FROM employees fallback_head
                 WHERE fallback_head.department_id = e.department_id AND fallback_head.rank_category_id < e.rank_category_id
                   AND fallback_head.employment_status = 'Regular' AND fallback_head.is_active = 1 AND fallback_head.deleted_at IS NULL)
            ) AS expected_head_rank,
            e.reports_to, et.created_by, creator.role AS creator_role, creator.employee_id AS creator_employee_id,
            creator_employee.rank_category_id AS creator_rank, creator_position.job_title AS creator_title,
            COUNT(rs.package_route_step_id) AS step_count,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.reviewer_employee_id END) AS first_employee_id,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.reviewer_user_id END) AS first_user_id,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.eligible_role END) AS first_role,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.eligible_rank_category_id END) AS first_rank,
            MAX(CASE WHEN rs.step_order = 1 THEN rs.action_status END) AS first_status
        FROM evaluation_packages ep
        JOIN departments d ON d.department_id = ep.department_id AND d.department_name <> 'Human Resources'
        JOIN evaluation_package_members pm ON pm.package_id = ep.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees e ON e.employee_id = ev.employee_id
        JOIN evaluation_templates et ON et.template_id = ev.template_id
        LEFT JOIN users creator ON creator.user_id = et.created_by
        LEFT JOIN employees creator_employee ON creator_employee.employee_id = creator.employee_id
        LEFT JOIN job_titles creator_position ON creator_position.job_title_id = creator_employee.job_title_id
        LEFT JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
        WHERE ep.evaluation_type IN ('Initial', 'Final')
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
          AND NOT EXISTS (SELECT 1 FROM evaluation_package_route_steps acted
              WHERE acted.package_id = ep.package_id AND acted.action_status = 'Approved')
        GROUP BY ep.package_id, ep.evaluation_type, ev.evaluation_id, e.employee_id,
                 e.employee_code, e.first_name, e.last_name,
                 e.rank_category_id, e.department_id, e.reports_to, et.created_by, creator.role, creator.employee_id,
                 ep.status, ev.status,
                 creator_employee.rank_category_id, creator_position.job_title");
    if (!$rows) return 0;

    $repaired = 0;
    while ($row = $rows->fetch_assoc()) {
        $rank = (int)$row['rank_category_id'];
        if (!in_array($rank, [1, 2, 3, 4, 5], true)) continue;
        $expected_count = 1;
        $expected_employee_id = (int)($row['expected_head_employee_id'] ?? 0);
        $expected_user_id = 0;
        $expected_role = null;
        $expected_rank = null;
        $head_rank = (int)($row['expected_head_rank'] ?? 0);
        $creator_is_ceo = ($row['creator_role'] ?? '') === 'President and CEO'
            || ((int)($row['creator_rank'] ?? 0) > 0 && (int)($row['creator_rank'] ?? 0) <= 2
                && preg_match('/president|chief executive officer|\\bceo\\b/i', (string)($row['creator_title'] ?? '')));
        if ($creator_is_ceo && $rank <= 3) {
            $expected_user_id = (int)$row['created_by'];
            $expected_employee_id = (int)($row['creator_employee_id'] ?? 0);
        } elseif ($head_rank > 0) {
            $expected_employee_id = 0;
            $expected_rank = $head_rank;
        } else {
            $expected_role = 'President and CEO';
            $expected_employee_id = 0;
        }
        $department_reviewer_pool_route = !($creator_is_ceo && $rank <= 3)
            && $head_rank > 0
            && (int)($row['first_rank'] ?? 0) === $head_rank && empty($row['first_role']);
        $valid = (int)$row['step_count'] === $expected_count
            && ($department_reviewer_pool_route || (
                (int)($row['first_employee_id'] ?? 0) === $expected_employee_id
                && (int)($row['first_user_id'] ?? 0) === $expected_user_id
                && ($row['first_role'] ?? null) === $expected_role
                && (int)($row['first_rank'] ?? 0) === (int)($expected_rank ?? 0)
            ));
        if ($valid) continue;

        $package_id = (int)$row['package_id'];
        // A submitted package with no route is an orphaned review, not a
        // not-yet-submitted one. Open its repaired first step immediately.
        $first_status = (string)($row['first_status'] ?? '');
        if ($first_status === '') {
            $first_status = in_array((string)($row['evaluation_status'] ?? ''), ['Pending Team Consolidation', 'Pending Review'], true)
                || in_array((string)($row['package_status'] ?? ''), ['Pending Consolidation', 'Pending Review'], true)
                ? 'Pending' : 'Waiting';
        }
        $conn->begin_transaction();
        try {
            $delete = $conn->prepare('DELETE FROM evaluation_package_route_steps WHERE package_id = ?');
            $delete->bind_param('i', $package_id);
            $delete->execute();
            $delete->close();
            createOrganizationPackageRoute($conn, $package_id, 0, (int)$row['evaluation_id']);
            if (in_array($first_status, ['Pending', 'Returned'], true)) {
                $open = $conn->prepare('UPDATE evaluation_package_route_steps SET action_status = ? WHERE package_id = ? AND step_order = 1');
                $open->bind_param('si', $first_status, $package_id);
                $open->execute();
                $open->close();
            }
            $clear = $conn->prepare('UPDATE evaluation_packages SET consolidator_employee_id = NULL, current_step_order = 1 WHERE package_id = ?');
            $clear->bind_param('i', $package_id);
            $clear->execute();
            $clear->close();
            $conn->commit();
            if ($first_status === 'Pending') {
                $employee_name = trim((string)($row['employee_name'] ?? 'employee'));
                $employee_code = trim((string)($row['employee_code'] ?? ''));
                $case_label = $employee_code !== '' ? $employee_name . ' (' . $employee_code . ')' : $employee_name;
                $notification_message = 'The ' . strtolower((string)$row['evaluation_type'])
                    . ' probationary evaluation for ' . $case_label
                    . ' is awaiting its assigned reporting-line reviewer.';
                notifyOrganizationPackageStepAssignees($conn, $package_id, 1,
                    'Probationary evaluation ready for review', $notification_message, true);
            }
            $repaired++;
        } catch (Throwable $error) {
            $conn->rollback();
            error_log('Unable to repair non-HR probationary route ' . $package_id . ': ' . $error->getMessage());
        }
    }
    $rows->close();
    return $repaired;
}

/**
 * A governance approver must remain independent from the employee-portal
 * reporting hierarchy. This prevents a President, CEO, VP, Manager, or other
 * reviewer from approving the same package again as the Board.
 */
function isEmployeeInOrganizationReviewHierarchy($conn, $employee_id)
{
    $employee_id = (int) $employee_id;
    if ($employee_id <= 0) return false;

    $staff_stmt = $conn->prepare('SELECT employee_id, reports_to FROM employees WHERE is_active = 1 AND deleted_at IS NULL');
    $staff_stmt->execute();
    $staff = $staff_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $staff_stmt->close();

    foreach ($staff as $person) {
        $next = !empty($person['reports_to']) ? (int) $person['reports_to'] : 0;
        $seen = [];
        while ($next > 0 && !isset($seen[$next])) {
            if ($next === $employee_id) return true;
            $seen[$next] = true;
            $parent_stmt = $conn->prepare('SELECT reports_to FROM employees WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL LIMIT 1');
            $parent_stmt->bind_param('i', $next); $parent_stmt->execute();
            $parent = $parent_stmt->get_result()->fetch_assoc(); $parent_stmt->close();
            $next = !empty($parent['reports_to']) ? (int) $parent['reports_to'] : 0;
        }
    }
    return false;
}

/**
 * After a standalone late-member package advances to an approval stage,
 * merge into a sibling at that SAME stage in the same department and cycle.
 * Original package membership, completed route steps and audit records remain historical.
 *
 * Returns the package_id that the caller should use for further processing:
 *   - The main/sibling package_id if a merge occurred (the standalone is now Cancelled).
 *   - The original package_id if no merge was needed.
 */
function tryMergeLateMemberPackageIntoSibling($conn, $package_id, $just_approved_step_order)
{
    $package_id = (int) $package_id;
    $type_row = $conn->query("SELECT evaluation_type FROM evaluation_packages WHERE package_id = $package_id LIMIT 1")->fetch_assoc();
    if (in_array($type_row['evaluation_type'] ?? '', ['Initial', 'Final'], true)) return $package_id;
    $conn->begin_transaction();
    try {
        // Serialize merges within a cohort, then re-read stages under these locks.
        $conn->query("SELECT ep.package_id FROM evaluation_packages ep
            JOIN evaluation_packages source ON source.package_id = $package_id
            WHERE ep.department_id = source.department_id AND ep.template_id = source.template_id
              AND ep.evaluation_type = source.evaluation_type
              AND ep.period_start = source.period_start AND ep.period_end = source.period_end
            ORDER BY ep.package_id FOR UPDATE");
        $result = mergeOrganizationPackageAtPendingStage($conn, $package_id, $just_approved_step_order);
        $conn->commit();
        return $result;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

// Internal: callers must hold the cohort locks via tryMergeLateMemberPackageIntoSibling.
function mergeOrganizationPackageAtPendingStage($conn, $package_id, $just_approved_step_order)
{
    $package_id    = (int) $package_id;
    $next_order    = $just_approved_step_order + 1;

    // Match the actual pending stage, never merely a broad package status.
    $next_step_row = $conn->query("SELECT rs.* FROM evaluation_package_route_steps rs
        JOIN evaluation_packages ep ON ep.package_id = rs.package_id
        WHERE rs.package_id = $package_id AND rs.step_order = $next_order
          AND ep.current_step_order = rs.step_order AND rs.action_status = 'Pending'
          AND ep.status NOT IN ('Cancelled', 'Approved and Applied') LIMIT 1")->fetch_assoc();
    if (!$next_step_row) {
        return $package_id;
    }

    // Get this package's identity.
    $pkg = $conn->query("SELECT department_id, template_id, evaluation_type, period_start, period_end
        FROM evaluation_packages WHERE package_id = $package_id LIMIT 1")->fetch_assoc();
    if (!$pkg) return $package_id;

    $dept_id = (int) $pkg['department_id'];
    $tmpl_id = (int) $pkg['template_id'];
    $pstart  = $conn->real_escape_string($pkg['period_start']);
    $pend    = $conn->real_escape_string($pkg['period_end']);
    $evaluation_type = $conn->real_escape_string($pkg['evaluation_type']);

    // Labels identify stages even when departments skip VP or route orders differ.
    $sibling = $conn->query("
        SELECT ep.package_id, ep.status, ep.current_step_order
        FROM evaluation_packages ep
        JOIN evaluation_package_route_steps target ON target.package_id = ep.package_id
            AND target.step_order = ep.current_step_order AND target.action_status = 'Pending'
        JOIN evaluation_package_route_steps source ON source.package_id = $package_id
            AND source.step_order = $next_order
        WHERE ep.department_id = $dept_id
          AND ep.template_id   = $tmpl_id
          AND ep.period_start  = '$pstart'
          AND ep.period_end    = '$pend'
          AND ep.evaluation_type = '$evaluation_type'
          AND ep.package_id   != $package_id
          AND ep.status NOT IN ('Cancelled', 'Approved and Applied', 'Pending Self-Ratings')
          AND target.step_type = source.step_type AND target.step_label = source.step_label
          AND target.eligible_role <=> source.eligible_role
          AND target.eligible_rank_category_id <=> source.eligible_rank_category_id
          AND (target.eligible_role IS NOT NULL OR target.eligible_rank_category_id IS NOT NULL
               OR ((target.reviewer_user_id <=> source.reviewer_user_id)
                   AND (target.reviewer_employee_id <=> source.reviewer_employee_id)))
        ORDER BY (target.claimed_at IS NOT NULL) DESC, ep.package_id
        LIMIT 1
    ")->fetch_assoc();

    if (!$sibling) return $package_id;

    $main_id = (int) $sibling['package_id'];

    // ── Move all members of the standalone package into the main package ──
    $members_res = $conn->query("SELECT evaluation_id, member_status FROM evaluation_package_members WHERE package_id = $package_id");
    $moved = 0;
    $main_step = (int) ($sibling['current_step_order'] ?? 1);
    while ($m = $members_res->fetch_assoc()) {
        $eval_id = (int) $m['evaluation_id'];
        $member_status = $conn->real_escape_string($m['member_status']);
        $conn->query("INSERT INTO evaluation_package_members
                (package_id, evaluation_id, member_status, joined_at_step)
            SELECT $main_id, $eval_id, '$member_status', $main_step
            WHERE NOT EXISTS (
                SELECT 1 FROM evaluation_package_members existing
                JOIN evaluations existing_ev ON existing_ev.evaluation_id = existing.evaluation_id
                JOIN evaluations incoming_ev ON incoming_ev.evaluation_id = $eval_id
                WHERE existing.package_id = $main_id
                  AND existing_ev.employee_id = incoming_ev.employee_id
            )
            ON DUPLICATE KEY UPDATE evaluation_id = VALUES(evaluation_id)");
        $moved++;
    }
    if ($moved === 0) return $package_id; // Nothing to move.

    // ── Recalculate the main package's shared behavior score ──
    recalculateOrganizationPackageBehaviorScore($conn, $main_id);

    // ── Cancel & skip the now-merged standalone package ──
    $conn->query("UPDATE evaluation_packages SET status = 'Cancelled', current_step_order = NULL WHERE package_id = $package_id");
    $conn->query("UPDATE evaluation_package_route_steps
        SET action_status = 'Skipped'
        WHERE package_id = $package_id AND action_status IN ('Waiting', 'Pending')");

    // ── Audit trail ──
    $conn->query("INSERT INTO evaluation_package_audit (package_id, action, remarks)
        VALUES ($package_id, 'MERGED',
            'Evaluation review merged into Review #$main_id at the same pending approval stage. Original membership and review history retained.')");
    $conn->query("INSERT INTO evaluation_package_audit (package_id, action, remarks)
        VALUES ($main_id, 'MEMBER_ADDED',
            'Members joined from Review #$package_id at the same pending approval stage. Prior reviews remain in the source evaluation review history.')");

    // Notify the active reviewer on the receiving package.
    $pending_step = $conn->query("SELECT reviewer_user_id, reviewer_employee_id, step_label
        FROM evaluation_package_route_steps
        WHERE package_id = $main_id AND action_status = 'Pending'
        ORDER BY step_order LIMIT 1")->fetch_assoc();
    if ($pending_step) {
        $rev_uid    = (int) ($pending_step['reviewer_user_id']    ?? 0);
        $rev_emp_id = (int) ($pending_step['reviewer_employee_id'] ?? 0);
        $msg = 'Additional team members reached this approval stage and joined this evaluation review. Please review the complete team before approving.';
        if ($rev_uid > 0) {
            createNotification($conn, $rev_uid, 'Team Evaluation Review Updated — Late Member Joined', $msg, BASE_URL . '/employee/team-evaluation-packages.php');
        } elseif ($rev_emp_id > 0) {
            notifyUsersForEmployee($conn, $rev_emp_id, 'Team Evaluation Review Updated — Late Member Joined', $msg, BASE_URL . '/employee/team-evaluation-packages.php');
        }
    }

    return $main_id;
}

function syncEvaluationToOrganizationPackage($conn, $evaluation_id)
{
    if (!ensureOrganizationEvaluationPackageSchema($conn)) return null;
    $stmt = $conn->prepare("SELECT ev.evaluation_id, ev.template_id, ev.evaluation_type, ev.evaluation_period_start, ev.evaluation_period_end,
            e.department_id, e.employee_id, e.first_name, e.last_name, e.job_title, et.template_name, d.department_name
        FROM evaluations ev
        JOIN employees e ON e.employee_id = ev.employee_id
        JOIN evaluation_templates et ON et.template_id = ev.template_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE ev.evaluation_id = ? LIMIT 1");
    $stmt->bind_param('i', $evaluation_id);
    $stmt->execute();
    $evaluation = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (($evaluation['evaluation_type'] ?? '') === 'Annual') return null;
    if (!$evaluation || empty($evaluation['department_id']) || empty($evaluation['evaluation_period_start']) || empty($evaluation['evaluation_period_end'])) return null;
    $department_id = (int) $evaluation['department_id'];
    $is_hr_package = isHumanResourcesPackageDepartment($conn, $department_id);
    $is_group_routed_package = isOrganizationPackageGroupRoutedDepartment($conn, $department_id);
    $template_id = (int) $evaluation['template_id'];
    $type = $evaluation['evaluation_type']; $start = $evaluation['evaluation_period_start']; $end = $evaluation['evaluation_period_end'];
    if (in_array($type, ['Initial', 'Final'], true)) {
        // An Initial/Final review belongs to exactly one employee. Never find a
        // same-cycle sibling or wait for the rest of the department to submit.
        $existing = $conn->prepare("SELECT ep.package_id, ep.status FROM evaluation_package_members pm
            JOIN evaluation_packages ep ON ep.package_id = pm.package_id
            WHERE pm.evaluation_id = ? AND ep.status <> 'Cancelled' ORDER BY ep.package_id DESC LIMIT 1");
        $existing->bind_param('i', $evaluation_id);
        $existing->execute();
        $individual_package = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($individual_package) {
            $package_id = (int)$individual_package['package_id'];
            if ($individual_package['status'] === 'Approved and Applied') return $package_id;
            $conn->query("UPDATE evaluation_package_members SET member_status = 'Normal', joined_at_step = 1 WHERE package_id = $package_id AND evaluation_id = " . (int)$evaluation_id);
        } else {
            $insert = $conn->prepare('INSERT INTO evaluation_packages (department_id, template_id, evaluation_type, period_start, period_end) VALUES (?, ?, ?, ?, ?)');
            $insert->bind_param('iisss', $department_id, $template_id, $type, $start, $end);
            $insert->execute();
            $package_id = (int)$insert->insert_id;
            $insert->close();
            createOrganizationPackageRoute($conn, $package_id, 0, $evaluation_id);
            $member = $conn->prepare("INSERT INTO evaluation_package_members (package_id, evaluation_id, member_status, joined_at_step) VALUES (?, ?, 'Normal', 1)");
            $member->bind_param('ii', $package_id, $evaluation_id);
            $member->execute();
            $member->close();
            $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'CREATED', 'Individual probationary evaluation submitted.')");
            $audit->bind_param('i', $package_id);
            $audit->execute();
            $audit->close();
        }
        // A returned self-rating resumes at its first reviewer after resubmission.
        $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Waiting', acted_at = NULL, comments = NULL WHERE package_id = $package_id AND step_order > 1");
        $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Pending', acted_at = NULL WHERE package_id = $package_id AND step_order = 1");
        $conn->query("UPDATE evaluation_packages SET status = 'Pending Review', current_step_order = 1, shared_behavior_score = NULL WHERE package_id = $package_id");
        notifyOrganizationPackageStepAssignees($conn, $package_id, 1,
            'Probationary Evaluation Ready for Review',
            trim(($evaluation['first_name'] ?? '') . ' ' . ($evaluation['last_name'] ?? '')) . " submitted their $type evaluation for review.");
        return $package_id;
    }
    // Prefer a same-cycle package that is still at step 1. This lets a
    // resubmission reuse its reset, empty package instead of creating another
    // active package beside it. Packages already past consolidation remain
    // untouched; late submissions still follow the standalone-package path.
    $find = $conn->prepare("SELECT ep.package_id, ep.consolidator_employee_id
        FROM evaluation_packages ep
        JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id AND rs.step_order = 1
        WHERE ep.department_id = ? AND ep.template_id = ?
          AND ep.period_start = ? AND ep.period_end = ?
          AND ep.evaluation_type = ?
          AND ep.status NOT IN ('Cancelled', 'Approved and Applied')
          AND rs.action_status IN ('Waiting', 'Pending')
        ORDER BY CASE WHEN NOT EXISTS (
            SELECT 1 FROM evaluation_package_members empty_pm WHERE empty_pm.package_id = ep.package_id
        ) THEN 0 ELSE 1 END, ep.updated_at DESC
        LIMIT 1");
    $find->bind_param('iisss', $department_id, $template_id, $start, $end, $type); $find->execute();
    $package = $find->get_result()->fetch_assoc(); $find->close();
    if (!$package) {
        // Fallback: look for exact period match if not found
        $find = $conn->prepare("SELECT package_id, consolidator_employee_id FROM evaluation_packages WHERE department_id = ? AND template_id = ? AND period_start = ? AND period_end = ? AND evaluation_type = ? AND status <> 'Cancelled' LIMIT 1");
        $find->bind_param('iisss', $department_id, $template_id, $start, $end, $type); $find->execute();
        $package = $find->get_result()->fetch_assoc(); $find->close();
    }
    if (!$package) {
        // Check if a cancelled package exists for the same period — reactivate it instead of inserting (avoids UNIQUE KEY duplicate error)
        $find_cancelled = $conn->prepare("SELECT package_id, consolidator_employee_id FROM evaluation_packages WHERE department_id = ? AND template_id = ? AND period_start = ? AND period_end = ? AND evaluation_type = ? AND status = 'Cancelled'
            AND NOT EXISTS (SELECT 1 FROM evaluation_package_audit a WHERE a.package_id = evaluation_packages.package_id AND a.action = 'MERGED') LIMIT 1");
        $find_cancelled->bind_param('iisss', $department_id, $template_id, $start, $end, $type); $find_cancelled->execute();
        $cancelled_pkg = $find_cancelled->get_result()->fetch_assoc(); $find_cancelled->close();

        if ($cancelled_pkg) {
            // Reactivate the cancelled package
            $package_id = (int) $cancelled_pkg['package_id'];
            $consolidator_id = $is_group_routed_package ? 0 : (!empty($cancelled_pkg['consolidator_employee_id']) ? (int)$cancelled_pkg['consolidator_employee_id'] : 0);
            $conn->query("UPDATE evaluation_packages SET status = 'Pending Self-Ratings', current_step_order = NULL WHERE package_id = $package_id");
            // Reset route steps — handle blank/empty action_status as well as 'Cancelled'
            $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Waiting', acted_at = NULL, comments = NULL WHERE package_id = $package_id");
            if ($is_hr_package) {
                $conn->query("UPDATE evaluation_package_route_steps
                    SET eligible_role = CASE WHEN step_order = 1 THEN 'HR Supervisor' ELSE 'HR Manager' END,
                        reviewer_employee_id = NULL, reviewer_user_id = NULL, claimed_at = NULL
                    WHERE package_id = $package_id AND step_order IN (1, 2) AND step_type <> 'Governance'");
                $conn->query("UPDATE evaluation_packages SET consolidator_employee_id = NULL WHERE package_id = $package_id");
            } elseif ($is_group_routed_package) {
                $supervisor_rank = hasOrganizationPackageRankReviewer($conn, $department_id, 4) ? 4 : 3;
                $step_two_filter = hasOrganizationPackageRankReviewer($conn, $department_id, 3) ? 'step_order IN (1, 2)' : 'step_order = 1';
                $conn->query("UPDATE evaluation_package_route_steps
                    SET eligible_role = NULL,
                        eligible_rank_category_id = CASE WHEN step_order = 1 THEN $supervisor_rank ELSE 3 END,
                        reviewer_employee_id = NULL, reviewer_user_id = NULL, claimed_at = NULL
                    WHERE package_id = $package_id AND $step_two_filter AND step_type <> 'Governance'");
                $conn->query("UPDATE evaluation_packages SET consolidator_employee_id = NULL WHERE package_id = $package_id");
            }
            // If no route steps exist at all, rebuild them from consolidator
            $step_count = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps WHERE package_id = $package_id")->fetch_assoc()['c'] ?? 0);
            if ($step_count === 0 && ($consolidator_id > 0 || $is_group_routed_package)) {
                createOrganizationPackageRoute($conn, $package_id, $consolidator_id, in_array($type, ['Initial', 'Final'], true) ? $evaluation_id : 0);
            }
            $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'REACTIVATED', 'Evaluation review reactivated after cancellation — new self-rating submission received.')");
            $audit->bind_param('i', $package_id); $audit->execute(); $audit->close();
        } else {
            // No package at all — create a fresh one
            $consolidator = getOrganizationPackageConsolidator($conn, $department_id);
            $consolidator_id = !$is_group_routed_package && $consolidator ? (int) $consolidator['employee_id'] : 0;
            $insert = $conn->prepare('INSERT INTO evaluation_packages (department_id, template_id, evaluation_type, period_start, period_end, consolidator_employee_id) VALUES (?, ?, ?, ?, ?, NULLIF(?, 0))');
            $insert->bind_param('iisssi', $department_id, $template_id, $type, $start, $end, $consolidator_id); $insert->execute();
            $package_id = (int) $insert->insert_id; $insert->close();
            if ($consolidator_id || $is_group_routed_package) createOrganizationPackageRoute($conn, $package_id, $consolidator_id, in_array($type, ['Initial', 'Final'], true) ? $evaluation_id : 0);
            $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'CREATED', 'Created from first submitted self-rating.')");
            $audit->bind_param('i', $package_id); $audit->execute(); $audit->close();
        }
    } else {
        $package_id = (int) $package['package_id'];
        $consolidator_id = !empty($package['consolidator_employee_id']) ? (int)$package['consolidator_employee_id'] : 0;
    }

    $pkg_info = $conn->query("SELECT status, current_step_order FROM evaluation_packages WHERE package_id = $package_id")->fetch_assoc();
    $pkg_status = $pkg_info['status'] ?? 'Pending Self-Ratings';
    $pkg_step = (int)($pkg_info['current_step_order'] ?? 0);

    $step1_row = $conn->query("SELECT action_status, step_label, step_type FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_order = 1 LIMIT 1")->fetch_assoc();
    $step1_status = $step1_row['action_status'] ?? 'Waiting';
    $step1_type = $step1_row['step_type'] ?? 'Consolidation';
    $step1_label = $step1_row['step_label'] ?? 'the next reviewer';

    $emp_fullname = trim(($evaluation['first_name'] ?? '') . ' ' . ($evaluation['last_name'] ?? ''));
    $emp_job_title = $evaluation['job_title'] ?? '';
    $tmpl_name = $evaluation['template_name'] ?? 'Evaluation';
    $dept_name = $evaluation['department_name'] ?? 'Department';

    // ── Determine whether this is a "normal" or "late rejoining" submission ──
    $is_normal = ($pkg_status === 'Pending Self-Ratings')
               || ($pkg_status === 'Pending Consolidation' && $step1_status === 'Pending');
    $is_approved_and_applied = ($pkg_status === 'Approved and Applied');

    // ── Step-1 already consolidated/approved? ──────────────────────────────────
    // If the package has already passed the supervisor's consolidation step (Step 1 = 'Approved'),
    // the late member must NOT rewind the in-progress package (which would drag already-reviewed
    // evaluations back to Step 1). Instead, create a brand-new standalone package just like we do
    // for 'Approved and Applied'.
    $step1_already_approved = ($step1_status === 'Approved');
    if ($step1_already_approved && !$is_approved_and_applied) {
        $is_approved_and_applied = true; // treat identically — spawn a new package
    }

    if ($is_approved_and_applied) {
        // ── Package is fully finalized OR has already passed Step 1: create a brand-new standalone package ──
        $new_consolidator = getOrganizationPackageConsolidator($conn, $department_id);
        $new_consolidator_id = $is_group_routed_package ? 0 : ($new_consolidator ? (int)$new_consolidator['employee_id'] : $consolidator_id);
        $insert_new = $conn->prepare('INSERT INTO evaluation_packages (department_id, template_id, evaluation_type, period_start, period_end, consolidator_employee_id) VALUES (?, ?, ?, ?, ?, NULLIF(?, 0))');
        $insert_new->bind_param('iisssi', $department_id, $template_id, $type, $start, $end, $new_consolidator_id);
        $insert_new->execute();
        $new_package_id = (int)$insert_new->insert_id;
        $insert_new->close();
        if ($new_consolidator_id > 0 || $is_group_routed_package) createOrganizationPackageRoute($conn, $new_package_id, $new_consolidator_id, in_array($type, ['Initial', 'Final'], true) ? $evaluation_id : 0);
        // Add the late member to the new package
        $member = $conn->prepare('INSERT INTO evaluation_package_members (package_id, evaluation_id, member_status, joined_at_step) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE member_status = VALUES(member_status), joined_at_step = VALUES(joined_at_step)');
        $late_status = 'Normal'; $late_step = 1;
        $member->bind_param('iisi', $new_package_id, $evaluation_id, $late_status, $late_step);
        $member->execute(); $member->close();
        // Open step 1 immediately so consolidation can begin
        $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Pending' WHERE package_id = $new_package_id AND step_order = 1 AND action_status = 'Waiting'");
        $conn->query("UPDATE evaluation_packages SET status = 'Pending Consolidation', current_step_order = 1 WHERE package_id = $new_package_id AND status = 'Pending Self-Ratings'");
        recalculateOrganizationPackageBehaviorScore($conn, $new_package_id);
        $audit_new = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'CREATED', ?)");
        $audit_remark_new = "Late submission by $emp_fullname — standalone evaluation review created because the original review had already passed Step 1 consolidation.";
        $audit_new->bind_param('is', $new_package_id, $audit_remark_new); $audit_new->execute(); $audit_new->close();
        // Notify the consolidator
        if ($new_consolidator_id > 0) {
            notifyUsersForEmployee($conn, $new_consolidator_id,
                'Late Member Self-Rating — New Evaluation Review Created',
                "$emp_fullname submitted their self-rating for $tmpl_name ($dept_name). A new consolidation review has been created for you (the original evaluation review is still progressing through approvals).",
                BASE_URL . '/employee/team-evaluation-packages.php');
        } elseif ($is_group_routed_package) {
            notifyOrganizationPackageStepAssignees($conn, $new_package_id, 1,
                'Late Member Self-Rating — New Evaluation Review Created',
                "$emp_fullname submitted their self-rating for $tmpl_name ($dept_name). An eligible department reviewer can claim the evaluation review and begin consolidation.");
        }
        return $new_package_id;
    }

    if ($is_normal) {
        // ── Standard path: member joins a package that is still at step 1 ──
        $member_status = 'Normal';
        $joined_step   = 1;
    } else {
        // ── Late path: package has already advanced past step 1 consolidation.
        //    Re-open step 1 so the supervisor can review this member through the normal interface.
        $member_status = 'Late Rejoined';
        $joined_step   = 1;
    }

    $member = $conn->prepare('INSERT INTO evaluation_package_members (package_id, evaluation_id, member_status, joined_at_step) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE member_status = VALUES(member_status), joined_at_step = VALUES(joined_at_step)');
    $member->bind_param('iisi', $package_id, $evaluation_id, $member_status, $joined_step);
    $member->execute();
    $member->close();

    // Recalculate shared behavior score now that the new member is included.
    recalculateOrganizationPackageBehaviorScore($conn, $package_id);

    if (!$is_normal) {
        // ── Re-open the package to step 1 so the supervisor reviews via the normal consolidation UI ──
        // Reset all steps above step 1 back to 'Waiting' (they will be re-approved in sequence).
        $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Waiting', acted_at = NULL WHERE package_id = $package_id AND step_order > 1");
        // Reset step 1 to 'Pending' (it may be 'Approved' or 'Waiting').
        $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Pending', acted_at = NULL WHERE package_id = $package_id AND step_order = 1");
        // Revert package status and current_step_order to reflect that consolidation must restart.
        $conn->query("UPDATE evaluation_packages SET status = 'Pending Consolidation', current_step_order = 1 WHERE package_id = $package_id");

        $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'LATE_MEMBER_REJOINED', ?)");
        $remark = "Late member $emp_fullname submitted self-rating while the evaluation review was $pkg_status. Review re-opened to consolidation (Step 1) for supervisor review.";
        $audit->bind_param('is', $package_id, $remark); $audit->execute(); $audit->close();

        // Notify the consolidator that the package was re-opened for a late member.
        $notif_title = 'Evaluation Review Re-Opened — Late Member Submitted Self-Rating';
        $notif_body  = $emp_fullname . ($emp_job_title ? ' (' . $emp_job_title . ')' : '') .
            ' submitted their self-evaluation for ' . $tmpl_name . ' after the evaluation review had already advanced. ' .
            'The review has been returned to Step 1 (Consolidation). Please adjust scores as needed and re-endorse.';
        if ($consolidator_id > 0) {
            notifyUsersForEmployee($conn, $consolidator_id, $notif_title, $notif_body, BASE_URL . '/employee/team-evaluation-packages.php');
        }
        if ($is_group_routed_package) {
            notifyOrganizationPackageStepAssignees($conn, $package_id, 1, $notif_title, $notif_body);
        }
        notifyOrganizationPackageStepAssignees($conn, $package_id, 1,
            'Evaluation Review Re-Opened for Late Member',
            "$emp_fullname ($dept_name) submitted their self-rating for $tmpl_name. The evaluation review has been re-opened to Step 1. Please include this member and re-endorse."
        );
    } else {
        // Trigger notification bell to the package consolidator upon member self-rating completion.
        $notif_title = 'Team Member Self-Rating Submitted';
        $notif_body  = $emp_fullname . ($emp_job_title ? ' (' . $emp_job_title . ')' : '') . ' submitted their self-evaluation for ' . $tmpl_name . '.';
        if ($consolidator_id > 0) {
            notifyUsersForEmployee($conn, $consolidator_id, $notif_title, $notif_body, BASE_URL . '/employee/team-evaluation-packages.php');
        }
        if ($is_group_routed_package) {
            notifyOrganizationPackageStepAssignees($conn, $package_id, 1, $notif_title, $notif_body);
        }
        if ($step1_status === 'Waiting') {
            // First submission for this package — open its configured first review stage.
            $open = $conn->prepare("UPDATE evaluation_package_route_steps SET action_status = 'Pending' WHERE package_id = ? AND step_order = 1 AND action_status = 'Waiting'");
            $open->bind_param('i', $package_id); $open->execute(); $open->close();
            $status_upd = $conn->prepare("UPDATE evaluation_packages SET status = 'Pending Consolidation', current_step_order = 1 WHERE package_id = ? AND status = 'Pending Self-Ratings'");
            $status_upd->bind_param('i', $package_id); $status_upd->execute(); $status_upd->close();
            if ($step1_type === 'Consolidation') {
                notifyOrganizationPackageStepAssignees($conn, $package_id, 1,
                    'Performance Evaluation Consolidation Started',
                    "$emp_fullname ($dept_name) submitted their self-rating for $tmpl_name. Consolidation can begin — other team members can still submit and will be included automatically."
                );
            } else {
                notifyOrganizationPackageStepAssignees($conn, $package_id, 1,
                    'Performance Evaluation Ready for Review',
                    "$emp_fullname ($dept_name) submitted their self-rating for $tmpl_name. The evaluation review is ready for $step1_label in the Performance Evaluation workflow."
                );
            }
        } else {
            // Step 1 already Pending or active — notify consolidator of the new member.
            notifyOrganizationPackageStepAssignees($conn, $package_id, 1,
                'New Evaluation Self-Rating Submitted',
                "$emp_fullname ($dept_name) submitted their self-rating for $tmpl_name and has been added to the ongoing consolidation."
            );
        }
    }
    return $package_id;
}

function getOrganizationPackageSubmissionSummary($conn, array $package)
{
    $package_id = (int) ($package['package_id'] ?? 0);
    $department_id = (int) ($package['department_id'] ?? 0);
    $template_id = (int) ($package['template_id'] ?? 0);
    $start = $package['period_start'] ?? '';
    $end = $package['period_end'] ?? '';

    $eval_type = $package['evaluation_type'] ?? null;
    $target_job_title_id = 0;
    $target_position_ids = [];
    if ($template_id > 0) {
        $t_stmt = $conn->prepare("SELECT evaluation_type, target_job_title_id FROM evaluation_templates WHERE template_id = ? LIMIT 1");
        $t_stmt->bind_param('i', $template_id);
        $t_stmt->execute();
        $t_row = $t_stmt->get_result()->fetch_assoc();
        $t_stmt->close();
        if (!$eval_type) $eval_type = $t_row['evaluation_type'] ?? 'Annual';
        $target_job_title_id = (int)($t_row['target_job_title_id'] ?? 0);
        $target_position_ids = getEvaluationTemplateTargetPositionIds($conn, $template_id);
    }
    $target_position_condition = $target_position_ids
        ? 'e.job_title_id IN (' . implode(',', array_map('intval', $target_position_ids)) . ')'
        : ($target_job_title_id > 0 ? 'e.job_title_id = ' . $target_job_title_id : '1 = 1');

    $non_reg_sql = "('Probationary', 'OJT', 'Trainee', 'Project Based', 'Project-Based')";
    if (in_array($eval_type, ['Initial', 'Final'], true)) {
        $stmt = $conn->prepare("SELECT e.employee_id, CONCAT(e.first_name, ' ', e.last_name) AS employee_name, e.job_title,
            (ev.deleted_at IS NULL AND ev.status NOT IN ('Draft','Pending Self-Rating','Returned','Rejected')) AS is_submitted
            FROM evaluation_package_members pm
            JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
            JOIN employees e ON e.employee_id = ev.employee_id
            WHERE pm.package_id = ? ORDER BY e.last_name, e.first_name");
        $stmt->bind_param('i', $package_id);
    } else {
        $stmt = $conn->prepare("SELECT DISTINCT e.employee_id, CONCAT(e.first_name, ' ', e.last_name) AS employee_name, e.job_title,
            (EXISTS(SELECT 1 FROM evaluation_package_members pm JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id WHERE pm.package_id = ? AND ev.employee_id = e.employee_id AND ev.deleted_at IS NULL AND ev.status NOT IN ('Draft','Pending Self-Rating','Returned','Rejected'))
             OR EXISTS(SELECT 1 FROM evaluations ev WHERE ev.employee_id = e.employee_id AND ev.template_id = ? AND ev.deleted_at IS NULL AND ev.status NOT IN ('Draft','Pending Self-Rating','Returned','Rejected'))) AS is_submitted
            FROM employees e JOIN users u ON u.employee_id = e.employee_id AND u.is_active = 1
            WHERE e.department_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL
              AND $target_position_condition
              AND (e.employment_status NOT IN $non_reg_sql OR e.employment_status IS NULL)
            ORDER BY e.last_name, e.first_name");
        $stmt->bind_param('iii', $package_id, $template_id, $department_id);
    }

    $stmt->execute();
    $members = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $submitted = count(array_filter($members, static fn($member) => (int) $member['is_submitted'] === 1));
    return ['members' => $members, 'submitted' => $submitted, 'required' => count($members)];
}

function recalculateOrganizationPackageBehaviorScore($conn, $package_id)
{
    $package_id = (int) $package_id;
    $package_stmt = $conn->prepare('SELECT ep.department_id, ep.template_id, ep.period_start, ep.period_end, ep.evaluation_type,
            et.behavior_framework_code, et.behavior_framework_version
        FROM evaluation_packages ep JOIN evaluation_templates et ON et.template_id = ep.template_id
        WHERE ep.package_id = ? LIMIT 1');
    $package_stmt->bind_param('i', $package_id);
    $package_stmt->execute();
    $package = $package_stmt->get_result()->fetch_assoc();
    $package_stmt->close();
    if (!$package) return 0.0;
    if (in_array($package['evaluation_type'], ['Initial', 'Final'], true)) {
        $conn->query("UPDATE evaluation_packages SET shared_behavior_score = NULL WHERE package_id = $package_id");
        return 0.0;
    }

    $department_id = (int) $package['department_id'];
    $template_id = (int) $package['template_id'];
    $framework_code = trim((string)($package['behavior_framework_code'] ?? ''));
    $framework_version = trim((string)($package['behavior_framework_version'] ?? ''));
    $use_framework = $framework_code !== '' && $framework_version !== '';
    $cohort_template_filter = $use_framework
        ? 'cohort_template.behavior_framework_code = ? AND cohort_template.behavior_framework_version = ?'
        : 'cohort_template.template_id = ?';
    $newer_template_filter = $use_framework
        ? 'newer_template.behavior_framework_code = ? AND newer_template.behavior_framework_version = ?'
        : 'newer_template.template_id = ?';
    $template_bind_type = $use_framework ? 'ss' : 'i';

    // Shared behavior uses a department, period, and versioned framework cohort.
    // Legacy templates without a framework code retain template-specific scoring.
    $result_stmt = $conn->prepare("SELECT
            AVG(participant_scores.individual_behavior) AS shared_behavior_score,
            COUNT(*) AS participant_count
        FROM (
            SELECT ev.employee_id, ev.evaluation_id,
                   ROUND(AVG(COALESCE(es.manager_override_score, es.supervisor_override_score,
                                      es.dept_manager_override_score, es.score_value)), 2) AS individual_behavior,
                   COUNT(DISTINCT ec.criterion_id) AS rated_behavior_count,
                   (SELECT COUNT(*)
                    FROM evaluation_criteria expected_ec
                    WHERE expected_ec.template_id = ev.template_id
                      AND expected_ec.section = 'Behavior') AS expected_behavior_count
            FROM evaluations ev
            JOIN evaluation_templates cohort_template ON cohort_template.template_id = ev.template_id
            JOIN evaluation_scores es ON es.evaluation_id = ev.evaluation_id
            JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                                       AND ec.template_id = ev.template_id
                                       AND ec.section = 'Behavior'
            WHERE ($cohort_template_filter)
              AND ev.evaluation_period_start = ?
              AND ev.evaluation_period_end = ?
              AND ev.deleted_at IS NULL
              AND ev.submitted_date IS NOT NULL
              AND ev.status NOT IN ('Draft', 'Pending Self-Rating', 'Returned', 'Rejected')
              AND EXISTS (
                  SELECT 1
                  FROM evaluation_package_members cohort_pm
                  JOIN evaluation_packages cohort_pkg ON cohort_pkg.package_id = cohort_pm.package_id
                  WHERE cohort_pm.evaluation_id = ev.evaluation_id
                    AND cohort_pkg.department_id = ?
                    AND cohort_pkg.period_start = ev.evaluation_period_start
                    AND cohort_pkg.period_end = ev.evaluation_period_end
                    AND cohort_pkg.status <> 'Cancelled'
                    AND cohort_pkg.evaluation_type NOT IN ('Initial', 'Final')
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM evaluations newer_ev
                  JOIN evaluation_templates newer_template ON newer_template.template_id = newer_ev.template_id
                  WHERE newer_ev.employee_id = ev.employee_id
                      AND ($newer_template_filter)
                    AND newer_ev.evaluation_period_start = ev.evaluation_period_start
                    AND newer_ev.evaluation_period_end = ev.evaluation_period_end
                    AND newer_ev.deleted_at IS NULL
                    AND newer_ev.submitted_date IS NOT NULL
                    AND newer_ev.status NOT IN ('Draft', 'Pending Self-Rating', 'Returned', 'Rejected')
                    AND EXISTS (
                        SELECT 1
                        FROM evaluation_package_members newer_pm
                        JOIN evaluation_packages newer_pkg ON newer_pkg.package_id = newer_pm.package_id
                        WHERE newer_pm.evaluation_id = newer_ev.evaluation_id
                          AND newer_pkg.department_id = ?
                          AND newer_pkg.period_start = newer_ev.evaluation_period_start
                          AND newer_pkg.period_end = newer_ev.evaluation_period_end
                          AND newer_pkg.status <> 'Cancelled'
                          AND newer_pkg.evaluation_type NOT IN ('Initial', 'Final')
                    )
                    AND (newer_ev.submitted_date > ev.submitted_date
                         OR (newer_ev.submitted_date = ev.submitted_date
                             AND newer_ev.evaluation_id > ev.evaluation_id))
              )
            GROUP BY ev.employee_id, ev.evaluation_id, ev.template_id
            HAVING expected_behavior_count > 0
               AND rated_behavior_count = expected_behavior_count
        ) participant_scores");
    if ($use_framework) {
        $result_stmt->bind_param('ssssissi', $framework_code, $framework_version,
            $package['period_start'], $package['period_end'],
            $department_id,
            $framework_code, $framework_version,
            $department_id);
    } else {
        $result_stmt->bind_param('issiii', $template_id,
            $package['period_start'], $package['period_end'],
            $department_id,
            $template_id,
            $department_id);
    }
    $result_stmt->execute();
    $result = $result_stmt->get_result()->fetch_assoc();
    $result_stmt->close();

    $participant_count = (int) ($result['participant_count'] ?? 0);
    $score = $participant_count > 0
        ? round((float) $result['shared_behavior_score'], 2)
        : null;

    // Keep every open package in this cohort on the same provisional score.
    // Finalized package results remain governed by the existing application flow.
    $score_assignment = $score === null ? 'shared_behavior_score = NULL' : 'shared_behavior_score = ?';
    $package_template_filter = $use_framework
        ? 'template_id IN (SELECT framework_template.template_id FROM evaluation_templates framework_template WHERE framework_template.behavior_framework_code = ? AND framework_template.behavior_framework_version = ?)'
        : 'template_id = ?';
    $update = $conn->prepare("UPDATE evaluation_packages
        SET $score_assignment
        WHERE department_id = ? AND $package_template_filter AND period_start = ? AND period_end = ?
          AND status NOT IN ('Approved and Applied', 'Cancelled')
          AND evaluation_type NOT IN ('Initial', 'Final')");
    if ($score === null) {
        if ($use_framework) {
            $update->bind_param('issss', $department_id, $framework_code, $framework_version, $package['period_start'], $package['period_end']);
        } else {
            $update->bind_param('iiss', $department_id, $template_id, $package['period_start'], $package['period_end']);
        }
    } else {
        if ($use_framework) {
            $update->bind_param('dissss', $score, $department_id, $framework_code, $framework_version, $package['period_start'], $package['period_end']);
        } else {
            $update->bind_param('diiss', $score, $department_id, $template_id, $package['period_start'], $package['period_end']);
        }
    }
    $update->execute();
    $update->close();

    return $score === null ? 0.0 : $score;
}

/** Capture open package cohorts containing the employee's current evaluations. */
function getEmployeeSharedBehaviorPackageCohorts($conn, $employee_id)
{
    $employee_id = (int) $employee_id;
    $stmt = $conn->prepare("SELECT DISTINCT ep.package_id, ep.department_id, ep.template_id, ep.period_start, ep.period_end
        FROM evaluations ev
        JOIN evaluation_package_members pm ON pm.evaluation_id = ev.evaluation_id
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        WHERE ev.employee_id = ? AND ev.deleted_at IS NULL
          AND ep.template_id = ev.template_id
          AND ep.period_start = ev.evaluation_period_start
          AND ep.period_end = ev.evaluation_period_end
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled')");
    $stmt->bind_param('i', $employee_id);
    $stmt->execute();
    $cohorts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $cohorts;
}

/** Capture pending internal package steps that need a new reviewer if this employee transfers departments. */
function getEmployeePendingPackageReviewAssignments($conn, $employee_id)
{
    $employee_id = (int) $employee_id;
    $stmt = $conn->prepare("SELECT rs.package_route_step_id, rs.package_id, rs.step_order, rs.step_label, rs.step_type,
               ep.department_id
        FROM evaluation_package_route_steps rs
        JOIN evaluation_packages ep ON ep.package_id = rs.package_id
        WHERE rs.reviewer_employee_id = ?
          AND rs.step_type IN ('Consolidation', 'Review')
          AND rs.action_status IN ('Pending', 'Waiting')
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled')");
    $stmt->bind_param('i', $employee_id);
    $stmt->execute();
    $assignments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $assignments;
}

/** Reassign outstanding internal review steps to an active reviewer in the package's original department. */
function reassignTransferredEmployeePackageReviews($conn, array $assignments, $employee_id, $previous_rank_category_id = 0)
{
    $employee_id = (int) $employee_id;
    foreach ($assignments as $assignment) {
        $package_id = (int) $assignment['package_id'];
        $department_id = (int) $assignment['department_id'];
        $step_id = (int) $assignment['package_route_step_id'];
        $step_type = (string) $assignment['step_type'];
        $preferred_rank = $step_type === 'Consolidation' ? 4 : (int) $previous_rank_category_id;

        $replacement_stmt = $conn->prepare("SELECT e.employee_id, e.job_title, u.user_id
            FROM employees e
            JOIN users u ON u.employee_id = e.employee_id AND u.is_active = 1 AND COALESCE(u.account_hold, 0) = 0
            WHERE e.department_id = ? AND e.employee_id <> ?
              AND e.is_active = 1 AND e.deleted_at IS NULL
            ORDER BY CASE
                WHEN e.rank_category_id = ? THEN 0
                WHEN e.rank_category_id = 3 THEN 1
                WHEN e.rank_category_id = 4 THEN 2
                ELSE 3
            END, e.employee_id
            LIMIT 1");
        $replacement_stmt->bind_param('iii', $department_id, $employee_id, $preferred_rank);
        $replacement_stmt->execute();
        $replacement = $replacement_stmt->get_result()->fetch_assoc();
        $replacement_stmt->close();
        if (!$replacement) {
            $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, user_id, action, remarks)
                VALUES (?, NULL, 'REVIEWER_REASSIGNMENT_REQUIRED', ?)");
            $remarks = "No active reviewer was found in the evaluation review's department after employee {$employee_id} transferred; this step needs an authorized reviewer assignment to continue.";
            $audit->bind_param('is', $package_id, $remarks);
            $audit->execute();
            $audit->close();
            continue;
        }

        $replacement_employee_id = (int) $replacement['employee_id'];
        $replacement_user_id = (int) $replacement['user_id'];
        $label_prefix = $step_type === 'Consolidation' ? 'Team consolidation — ' : 'Review — ';
        $step_label = $label_prefix . (string) $replacement['job_title'];
        $update_step = $conn->prepare("UPDATE evaluation_package_route_steps
            SET reviewer_employee_id = ?, reviewer_user_id = ?, step_label = ?
            WHERE package_route_step_id = ? AND action_status IN ('Pending', 'Waiting')");
        $update_step->bind_param('iisi', $replacement_employee_id, $replacement_user_id, $step_label, $step_id);
        $update_step->execute();
        $step_updated = $update_step->affected_rows > 0;
        $update_step->close();

        if ($step_updated && $step_type === 'Consolidation') {
            $update_consolidator = $conn->prepare('UPDATE evaluation_packages SET consolidator_employee_id = ? WHERE package_id = ?');
            $update_consolidator->bind_param('ii', $replacement_employee_id, $package_id);
            $update_consolidator->execute();
            $update_consolidator->close();
        }

        if ($step_updated) {
            $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, user_id, action, remarks)
                VALUES (?, NULL, 'REVIEWER_REASSIGNED_AFTER_TRANSFER', ?)");
            $remarks = "Pending {$step_type} reviewer reassigned after employee {$employee_id} transferred departments.";
            $audit->bind_param('is', $package_id, $remarks);
            $audit->execute();
            $audit->close();
        }
    }
}

/** Recalculate each affected department/template/period cohort once. */
function recalculateSharedBehaviorCohorts($conn, array $cohorts)
{
    $seen_cohorts = [];
    foreach ($cohorts as $cohort) {
        $package_id = (int) ($cohort['package_id'] ?? 0);
        if ($package_id <= 0) continue;

        $cohort_key = implode('|', [
            (int) $cohort['department_id'],
            (int) $cohort['template_id'],
            (string) $cohort['period_start'],
            (string) $cohort['period_end'],
        ]);
        if (isset($seen_cohorts[$cohort_key])) continue;
        $seen_cohorts[$cohort_key] = true;
        recalculateOrganizationPackageBehaviorScore($conn, $package_id);
    }
}

/** Recalculate open cohorts after employee deletion and close packages left empty by the deletion. */
function refreshSharedBehaviorAfterEmployeeDeletion($conn, array $cohorts, $actor_user_id = null)
{
    // The employee's evaluation rows have already been removed by the
    // employee foreign-key cascade, so this recalculates from survivors.
    recalculateSharedBehaviorCohorts($conn, $cohorts);

    $seen_cohorts = [];
    foreach ($cohorts as $cohort) {
        $package_id = (int) ($cohort['package_id'] ?? 0);
        if ($package_id <= 0) continue;
        $cohort_key = implode('|', [
            (int) $cohort['department_id'],
            (int) $cohort['template_id'],
            (string) $cohort['period_start'],
            (string) $cohort['period_end'],
        ]);
        if (isset($seen_cohorts[$cohort_key])) continue;
        $seen_cohorts[$cohort_key] = true;

        // Do not leave a pending/reviewable package behind when the deleted
        // employee was its final member.
        $empty_stmt = $conn->prepare("SELECT ep.package_id
            FROM evaluation_packages ep
            WHERE ep.department_id = ? AND ep.template_id = ?
              AND ep.period_start = ? AND ep.period_end = ?
              AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
              AND NOT EXISTS (
                  SELECT 1 FROM evaluation_package_members pm WHERE pm.package_id = ep.package_id
              )");
        $empty_stmt->bind_param('iiss', $cohort['department_id'], $cohort['template_id'], $cohort['period_start'], $cohort['period_end']);
        $empty_stmt->execute();
        $empty_packages = $empty_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $empty_stmt->close();

        foreach ($empty_packages as $empty_package) {
            $empty_package_id = (int) $empty_package['package_id'];
            $skip_steps = $conn->prepare("UPDATE evaluation_package_route_steps
                SET action_status = 'Skipped', acted_at = NULL
                WHERE package_id = ? AND action_status IN ('Waiting', 'Pending')");
            $skip_steps->bind_param('i', $empty_package_id);
            $skip_steps->execute();
            $skip_steps->close();

            $cancel = $conn->prepare("UPDATE evaluation_packages
                SET status = 'Cancelled', current_step_order = NULL
                WHERE package_id = ? AND status NOT IN ('Approved and Applied', 'Cancelled')");
            $cancel->bind_param('i', $empty_package_id);
            $cancel->execute();
            $cancelled = $cancel->affected_rows > 0;
            $cancel->close();

            if ($cancelled) {
                if ((int) $actor_user_id > 0) {
                    $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, user_id, action, remarks)
                        VALUES (?, ?, 'EMPTY_PACKAGE_CANCELLED', 'Evaluation review cancelled because permanent employee deletion removed its final evaluation member.')");
                    $audit->bind_param('ii', $empty_package_id, $actor_user_id);
                } else {
                    $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, user_id, action, remarks)
                        VALUES (?, NULL, 'EMPTY_PACKAGE_CANCELLED', 'Evaluation review cancelled because permanent employee deletion removed its final evaluation member.')");
                    $audit->bind_param('i', $empty_package_id);
                }
                $audit->execute();
                $audit->close();
            }
        }
    }
}

/** True when a still-open package shares a cycle with already-approved results. */
function hasOpenProgressiveEvaluationCohort($conn)
{
    $result = $conn->query("SELECT EXISTS(
        SELECT 1
        FROM evaluation_packages completed_pkg
        JOIN evaluation_package_members completed_member ON completed_member.package_id = completed_pkg.package_id
        JOIN evaluations completed_eval ON completed_eval.evaluation_id = completed_member.evaluation_id
        WHERE completed_pkg.status = 'Approved and Applied'
          AND completed_pkg.evaluation_type NOT IN ('Initial', 'Final')
          AND completed_eval.status = 'Approved'
          AND EXISTS (
              SELECT 1
              FROM evaluation_packages open_pkg
              JOIN evaluation_package_members open_member ON open_member.package_id = open_pkg.package_id
              WHERE open_pkg.department_id = completed_pkg.department_id
                AND open_pkg.template_id = completed_pkg.template_id
                AND open_pkg.period_start = completed_pkg.period_start
                AND open_pkg.period_end = completed_pkg.period_end
                AND open_pkg.package_id <> completed_pkg.package_id
                AND open_pkg.status NOT IN ('Approved and Applied', 'Cancelled')
                AND open_pkg.evaluation_type NOT IN ('Initial', 'Final')
                AND open_member.evaluation_id <> completed_eval.evaluation_id
          )
    ) AS has_open_cohort");
    if (!$result) return false;
    return (bool) ($result->fetch_assoc()['has_open_cohort'] ?? false);
}

/**
 * Scan all packages in 'Pending Self-Ratings' or with Step 1 'Waiting'
 * and automatically unlock them to 'Pending Consolidation' (Step 1 'Pending')
 * if all required department members have completed their self-ratings.
 */
function syncWaitingOrganizationPackages($conn)
{
    if (!ensureOrganizationEvaluationPackageSchema($conn)) return;

    $stmt = $conn->query("SELECT package_id, department_id, template_id, evaluation_type, period_start, period_end, status, consolidator_employee_id 
        FROM evaluation_packages 
        WHERE status = 'Pending Self-Ratings' OR package_id IN (
            SELECT package_id FROM evaluation_package_route_steps WHERE step_order = 1 AND action_status = 'Waiting'
        )");
    if (!$stmt) return;

    $pkgs = $stmt->fetch_all(MYSQLI_ASSOC);
    foreach ($pkgs as $pkg) {
        $pkg_id = (int)$pkg['package_id'];
        $member_count = (int) ($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_members WHERE package_id = $pkg_id")->fetch_assoc()['c'] ?? 0);
        if ($member_count === 0) {
            continue;
        }
        $summary = getOrganizationPackageSubmissionSummary($conn, $pkg);
        // Unlock as soon as at least 1 member has submitted — no need to wait for the whole team.
        if ($summary['submitted'] >= 1) {
            $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Pending' WHERE package_id = $pkg_id AND step_order = 1 AND action_status = 'Waiting'");
            $conn->query("UPDATE evaluation_packages SET status = 'Pending Consolidation', current_step_order = 1 WHERE package_id = $pkg_id AND status = 'Pending Self-Ratings'");
            recalculateOrganizationPackageBehaviorScore($conn, $pkg_id);
        }
    }

    // Repair existing duplicates too, including packages created before this fix.
    $pending = $conn->query("SELECT ep.package_id, ep.current_step_order
        FROM evaluation_packages ep
        JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
            AND rs.step_order = ep.current_step_order AND rs.action_status = 'Pending'
        WHERE ep.status NOT IN ('Cancelled', 'Approved and Applied')
        ORDER BY ep.package_id DESC")->fetch_all(MYSQLI_ASSOC);
    foreach ($pending as $package) {
        tryMergeLateMemberPackageIntoSibling($conn, (int)$package['package_id'], (int)$package['current_step_order'] - 1);
    }
}

/**
 * Returns all late catch-up members pending supervisor review for packages where
 * the given employee is the consolidator.
 */
function getLatePackageMembersForSupervisor($conn, $consolidator_employee_id)
{
    $consolidator_employee_id = (int) $consolidator_employee_id;
    $stmt = $conn->prepare("
        SELECT pm.package_id, pm.evaluation_id, pm.member_status, pm.joined_at_step,
               ep.status AS package_status, d.department_name, et.template_name,
               ep.period_start, ep.period_end,
               CONCAT(emp.first_name, ' ', emp.last_name) AS member_name,
               emp.job_title, emp.employee_code
        FROM evaluation_package_members pm
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees emp ON emp.employee_id = ev.employee_id
        JOIN departments d ON d.department_id = ep.department_id
        JOIN evaluation_templates et ON et.template_id = ep.template_id
        WHERE ep.consolidator_employee_id = ?
          AND pm.member_status = 'Pending Supervisor Catchup'
        ORDER BY pm.package_id, emp.last_name, emp.first_name
    ");
    $stmt->bind_param('i', $consolidator_employee_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Returns all late catch-up members pending HR/package-reviewer endorsement across all packages.
 * Used by HR Managers, HR Supervisors, and Admins.
 */
function getLatePackageMembersForHRManager($conn)
{
    $stmt = $conn->query("
        SELECT pm.package_id, pm.evaluation_id, pm.member_status, pm.joined_at_step,
               ep.status AS package_status, d.department_name, et.template_name,
               ep.period_start, ep.period_end,
               CONCAT(emp.first_name, ' ', emp.last_name) AS member_name,
               emp.job_title, emp.employee_code,
               CONCAT(sup.first_name, ' ', sup.last_name) AS supervisor_name
        FROM evaluation_package_members pm
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees emp ON emp.employee_id = ev.employee_id
        JOIN departments d ON d.department_id = ep.department_id
        JOIN evaluation_templates et ON et.template_id = ep.template_id
        LEFT JOIN employees sup ON sup.employee_id = ep.consolidator_employee_id
        WHERE pm.member_status = 'Pending HR Catchup'
        ORDER BY pm.package_id, emp.last_name, emp.first_name
    ");
    return $stmt ? $stmt->fetch_all(MYSQLI_ASSOC) : [];
}

/**
 * Returns late catch-up members (Pending HR Catchup) for packages where
 * the given employee is the CURRENT ACTIVE reviewer (i.e. they have a Pending step).
 * This allows the AP Manager, VP, etc. to endorse catch-up members for their own package
 * without requiring an HR role.
 */
function getLatePackageMembersForCurrentReviewer($conn, $reviewer_employee_id)
{
    $reviewer_employee_id = (int) $reviewer_employee_id;
    if ($reviewer_employee_id <= 0) return [];

    // Find packages where this employee is the current active reviewer
    $stmt = $conn->prepare("
        SELECT pm.package_id, pm.evaluation_id, pm.member_status, pm.joined_at_step,
               ep.status AS package_status, d.department_name, et.template_name,
               ep.period_start, ep.period_end,
               CONCAT(emp.first_name, ' ', emp.last_name) AS member_name,
               emp.job_title, emp.employee_code,
               CONCAT(sup.first_name, ' ', sup.last_name) AS supervisor_name
        FROM evaluation_package_members pm
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees emp ON emp.employee_id = ev.employee_id
        JOIN departments d ON d.department_id = ep.department_id
        JOIN evaluation_templates et ON et.template_id = ep.template_id
        LEFT JOIN employees sup ON sup.employee_id = ep.consolidator_employee_id
        WHERE pm.member_status = 'Pending HR Catchup'
          AND ep.package_id IN (
              SELECT rs.package_id FROM evaluation_package_route_steps rs
              WHERE rs.reviewer_employee_id = ? AND rs.action_status = 'Pending'
          )
        ORDER BY pm.package_id, emp.last_name, emp.first_name
    ");
    $stmt->bind_param('i', $reviewer_employee_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Advances a late catch-up member one step in the chain:
 *   Supervisor → 'Pending HR Catchup' → HR Manager (or current active package reviewer) → 'Catchup Endorsed'
 *
 * @param string $endorser_role  'supervisor' | 'hr_manager' | 'package_reviewer'
 */
function endorseLatePackageMember($conn, $package_id, $evaluation_id, $endorser_role, $endorser_employee_id, $comments = '')
{
    $package_id    = (int) $package_id;
    $evaluation_id = (int) $evaluation_id;

    // Fetch member + package info
    $row = $conn->query("
        SELECT pm.member_status, pm.joined_at_step,
               ep.consolidator_employee_id, ep.current_step_order, ep.status AS package_status,
               d.department_name, et.template_name,
               CONCAT(emp.first_name, ' ', emp.last_name) AS member_name
        FROM evaluation_package_members pm
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees emp ON emp.employee_id = ev.employee_id
        JOIN departments d ON d.department_id = ep.department_id
        JOIN evaluation_templates et ON et.template_id = ep.template_id
        WHERE pm.package_id = $package_id AND pm.evaluation_id = $evaluation_id
        LIMIT 1
    ")->fetch_assoc();
    if (!$row) return ['ok' => false, 'message' => 'Catch-up member record not found.'];

    $current_status = $row['member_status'];
    $member_name    = $row['member_name'];
    $dept_name      = $row['department_name'];
    $tmpl_name      = $row['template_name'];
    $pkg_status     = $row['package_status'];
    $consolidator_id = (int)($row['consolidator_employee_id'] ?? 0);
    $pkg_step       = (int)($row['current_step_order'] ?? 0);

    if ($endorser_role === 'supervisor' && $current_status === 'Pending Supervisor Catchup') {
        // Advance to HR catch-up stage
        $conn->query("UPDATE evaluation_package_members SET member_status = 'Pending HR Catchup' WHERE package_id = $package_id AND evaluation_id = $evaluation_id");
        // Notify HR Managers
        $hr_mgrs = $conn->query("SELECT user_id FROM users WHERE role = 'HR Manager' AND is_active = 1 AND deleted_at IS NULL");
        while ($hr = $hr_mgrs->fetch_assoc()) {
            createNotification($conn, (int)$hr['user_id'],
                'Late Member Catch-Up — HR Review Required',
                "$member_name submitted their evaluation for $tmpl_name ($dept_name). The Supervisor has endorsed them. Please review and endorse to allow them to join the active evaluation review.",
                BASE_URL . '/employee/team-evaluation-packages.php');
        }
        // Log audit
        $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'CATCHUP_SUPERVISOR_ENDORSED', ?)");
        $remark = "Supervisor endorsed late member $member_name. Forwarded to HR Manager for catch-up review.";
        $audit->bind_param('is', $package_id, $remark); $audit->execute(); $audit->close();
        return ['ok' => true, 'message' => "$member_name endorsed and forwarded to HR Manager for review."];
    }

    if (in_array($endorser_role, ['hr_manager', 'package_reviewer'], true) && $current_status === 'Pending HR Catchup') {
        // Final catch-up endorsement — member is now part of the active pipeline
        $conn->query("UPDATE evaluation_package_members SET member_status = 'Catchup Endorsed' WHERE package_id = $package_id AND evaluation_id = $evaluation_id");

        // Recalculate shared score to include the late member
        recalculateOrganizationPackageBehaviorScore($conn, $package_id);

        // Notify the current active package holder
        $current_step_stmt = $conn->query("SELECT reviewer_user_id, reviewer_employee_id, step_label
            FROM evaluation_package_route_steps
            WHERE package_id = $package_id AND action_status = 'Pending'
            ORDER BY step_order LIMIT 1");
        $active_step = $current_step_stmt ? $current_step_stmt->fetch_assoc() : null;

        if ($active_step) {
            $endorser_label = $endorser_role === 'package_reviewer' ? 'Evaluation Reviewer' : 'HR Manager';
            $notif_msg = "$member_name has completed Supervisor and $endorser_label catch-up review for $tmpl_name ($dept_name). They have been added to your active evaluation review. The shared Behavior score has been updated.";
            if (!empty($active_step['reviewer_employee_id'])) {
                notifyUsersForEmployee($conn, (int)$active_step['reviewer_employee_id'],
                    'Late Member Added — Verified', $notif_msg, BASE_URL . '/employee/team-evaluation-packages.php');
            } elseif (!empty($active_step['reviewer_user_id'])) {
                createNotification($conn, (int)$active_step['reviewer_user_id'],
                    'Late Member Added — Verified', $notif_msg, BASE_URL . '/employee/team-evaluation-packages.php');
            }
        }

        // If package is already Approved and Applied, start the independent finalization track
        if ($pkg_status === 'Approved and Applied') {
            finalizeLatePackageMember($conn, $package_id, $evaluation_id);
        }

        $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'CATCHUP_HR_ENDORSED', ?)");
        $who = $endorser_role === 'package_reviewer' ? 'Evaluation Reviewer (Active Holder)' : 'HR Manager';
        $remark = "$who endorsed late member $member_name. Member is now part of the active evaluation review.";
        $audit->bind_param('is', $package_id, $remark); $audit->execute(); $audit->close();
        return ['ok' => true, 'message' => "$member_name has been endorsed and added to the active evaluation review."];
    }

    return ['ok' => false, 'message' => "Cannot endorse: member status '$current_status' is not valid for this endorser role."];
}

/**
 * Applies individual performance results for a late member after the main package is finalized.
 * Recalculates the department shared score and logs the finalization event.
 */
function finalizeLatePackageMember($conn, $package_id, $evaluation_id)
{
    $package_id    = (int) $package_id;
    $evaluation_id = (int) $evaluation_id;

    // Fetch the finalized package's cohort identity and scoring weights.
    $pkg = $conn->query("SELECT ep.department_id, ep.template_id, ep.period_start, ep.period_end,
            et.kra_weight, et.behavior_weight
        FROM evaluation_packages ep JOIN evaluation_templates et ON et.template_id = ep.template_id
        WHERE ep.package_id = $package_id LIMIT 1")->fetch_assoc();
    if (!$pkg) return false;

    // A late member belongs to the same department/template/period cohort even
    // when the original package has already been finalized. Carry forward each
    // prior finalized shared score, then add each newly endorsed member's own
    // effective behavior average.
    $department_id = (int) $pkg['department_id'];
    $template_id = (int) $pkg['template_id'];
    $period_start = $conn->real_escape_string($pkg['period_start']);
    $period_end = $conn->real_escape_string($pkg['period_end']);
    $cohort = $conn->query("SELECT DISTINCT ev.evaluation_id, ev.kra_subtotal,
            ev.behavior_average AS behavior_score, 'prior' AS score_source
        FROM evaluation_package_members pm
        JOIN evaluation_packages cohort_pkg ON cohort_pkg.package_id = pm.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        WHERE cohort_pkg.department_id = $department_id
          AND cohort_pkg.template_id = $template_id
          AND cohort_pkg.period_start = '$period_start'
          AND cohort_pkg.period_end = '$period_end'
          AND cohort_pkg.status = 'Approved and Applied'
          AND cohort_pkg.package_id <> $package_id
          AND pm.member_status IN ('Normal', 'Late Rejoined', 'Catchup Endorsed', 'Catchup Complete')
        UNION ALL
        SELECT ev.evaluation_id, ev.kra_subtotal,
            (SELECT AVG(COALESCE(es.manager_override_score, es.supervisor_override_score,
                                 es.dept_manager_override_score, es.score_value))
             FROM evaluation_scores es
             JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
             WHERE es.evaluation_id = ev.evaluation_id AND ec.section = 'Behavior') AS behavior_score,
            'new' AS score_source
        FROM evaluation_package_members pm
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        WHERE pm.package_id = $package_id AND pm.member_status = 'Catchup Endorsed'");
    if (!$cohort || $cohort->num_rows === 0) return false;

    $cohort_members = $cohort->fetch_all(MYSQLI_ASSOC);
    $score_total = 0.0;
    $score_count = 0;
    $new_member_count = 0;
    foreach ($cohort_members as $member) {
        if ($member['behavior_score'] !== null) {
            $score_total += (float) $member['behavior_score'];
            $score_count++;
            if ($member['score_source'] === 'new') $new_member_count++;
        }
    }
    if ($score_count === 0 || $new_member_count === 0) return false;
    $new_score = round($score_total / $score_count, 2);

    $kra_weight      = (float) $pkg['kra_weight'];
    $behavior_weight = (float) $pkg['behavior_weight'];
    $update = $conn->prepare("UPDATE evaluations SET behavior_average = ?, total_score = ?, performance_level = ?, status = 'Approved', approved_date = NOW() WHERE evaluation_id = ?");
    foreach ($cohort_members as $member) {
        $member_id = (int) $member['evaluation_id'];
        $total = calculateEvalTotal((float) $member['kra_subtotal'], $new_score, $kra_weight, $behavior_weight);
        $level = getPerformanceLevel($total);
        $update->bind_param('ddsi', $new_score, $total, $level, $member_id);
        $update->execute();
    }
    $update->close();

    $cohort_score = $conn->prepare("UPDATE evaluation_packages SET shared_behavior_score = ?
        WHERE department_id = ? AND template_id = ? AND period_start = ? AND period_end = ?
          AND status = 'Approved and Applied'");
    $cohort_score->bind_param('diiss', $new_score, $department_id, $template_id, $pkg['period_start'], $pkg['period_end']);
    $cohort_score->execute();
    $cohort_score->close();

    $conn->query("UPDATE evaluation_package_members SET member_status = 'Catchup Complete' WHERE package_id = $package_id AND evaluation_id = $evaluation_id");

    $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks) VALUES (?, 'LATE_MEMBER_FINALIZED', ?)");
    $remark = "Late member evaluation ID $evaluation_id finalized. Progressive shared behavior score $new_score was applied across $score_count completed cohort members.";
    $audit->bind_param('is', $package_id, $remark); $audit->execute(); $audit->close();

    // Notify the late member
    $member_user = $conn->query("SELECT u.user_id FROM evaluations ev JOIN users u ON u.employee_id = ev.employee_id WHERE ev.evaluation_id = $evaluation_id LIMIT 1")->fetch_assoc();
    if ($member_user) {
        createNotification($conn, (int)$member_user['user_id'],
            'Evaluation Approved & Finalized',
            'Your evaluation has completed the full organizational review and your final performance result has been applied.',
            BASE_URL . '/employee/evaluation-history.php');
    }
    return true;
}

function applyOrganizationPackageResults($conn, $package_id)
{
    $package_id = (int) $package_id;
    $stmt = $conn->prepare("SELECT ep.status, ep.evaluation_type, ep.shared_behavior_score, ep.department_id, ep.template_id,
            ep.period_start, ep.period_end, et.kra_weight, et.behavior_weight
        FROM evaluation_packages ep JOIN evaluation_templates et ON et.template_id = ep.template_id
        WHERE ep.package_id = ? LIMIT 1");
    $stmt->bind_param('i', $package_id); $stmt->execute(); $package = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$package) return false;
    // Idempotent lock: never re-apply or mutate an already finalized package.
    if (($package['status'] ?? '') === 'Approved and Applied') {
        return true;
    }
    if (in_array($package['evaluation_type'], ['Initial', 'Final'], true)) {
        $members = $conn->prepare("SELECT ev.evaluation_id FROM evaluation_package_members pm
            JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
            WHERE pm.package_id = ? AND ev.status = 'Pending Team Consolidation'
              AND EXISTS (SELECT 1 FROM evaluation_scores es JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                          WHERE es.evaluation_id = ev.evaluation_id AND ec.section = 'KRA')
              AND EXISTS (SELECT 1 FROM evaluation_scores es JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                          WHERE es.evaluation_id = ev.evaluation_id AND ec.section = 'Behavior')");
        $members->bind_param('i', $package_id);
        $members->execute();
        $result = $members->get_result();
        if ($result->num_rows !== 1) { $members->close(); return false; }
        $evaluation_id = (int)$result->fetch_assoc()['evaluation_id'];
        $members->close();
        if (!recalculateEvaluationScores($conn, $evaluation_id)) return false;
        $approved = $conn->prepare("UPDATE evaluations SET status = 'Approved', approved_date = NOW() WHERE evaluation_id = ?");
        $approved->bind_param('i', $evaluation_id);
        $approved->execute();
        $approved->close();
        return true;
    }
    if ($package['shared_behavior_score'] === null) return false;
    $score = (float) $package['shared_behavior_score'];
    $kra_weight = (float) $package['kra_weight']; $behavior_weight = (float) $package['behavior_weight'];
    $members = $conn->prepare("SELECT e.evaluation_id, e.kra_subtotal FROM evaluation_package_members pm JOIN evaluations e ON e.evaluation_id = pm.evaluation_id WHERE pm.package_id = ? AND pm.member_status IN ('Normal', 'Late Rejoined', 'Catchup Endorsed')");
    $members->bind_param('i', $package_id); $members->execute(); $result = $members->get_result();
    while ($evaluation = $result->fetch_assoc()) {
        $total = calculateEvalTotal((float) $evaluation['kra_subtotal'], $score, $kra_weight, $behavior_weight);
        $level = getPerformanceLevel($total); $evaluation_id = (int) $evaluation['evaluation_id'];
        $update = $conn->prepare("UPDATE evaluations SET behavior_average = ?, total_score = ?, performance_level = ?, status = 'Approved', approved_date = NOW() WHERE evaluation_id = ?");
        $update->bind_param('ddsi', $score, $total, $level, $evaluation_id); $update->execute(); $update->close();
    }
    $members->close();

    // The shared score is progressive for the entire department/template/period
    // cohort. Once this package is finalized, carry the latest shared value and
    // final score into earlier finalized evaluations in that same cohort.
    $department_id = (int) $package['department_id'];
    $template_id = (int) $package['template_id'];
    $period_start = $conn->real_escape_string($package['period_start']);
    $period_end = $conn->real_escape_string($package['period_end']);
    $prior_members = $conn->query("SELECT DISTINCT ev.evaluation_id, ev.kra_subtotal
        FROM evaluation_package_members pm
        JOIN evaluation_packages prior_pkg ON prior_pkg.package_id = pm.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        WHERE prior_pkg.department_id = $department_id
          AND prior_pkg.template_id = $template_id
          AND prior_pkg.period_start = '$period_start'
          AND prior_pkg.period_end = '$period_end'
          AND prior_pkg.status = 'Approved and Applied'
          AND prior_pkg.evaluation_type NOT IN ('Initial', 'Final')
          AND prior_pkg.package_id <> $package_id
          AND pm.member_status IN ('Normal', 'Late Rejoined', 'Catchup Endorsed', 'Catchup Complete')");
    if ($prior_members) {
        $update_prior = $conn->prepare("UPDATE evaluations
            SET behavior_average = ?, total_score = ?, performance_level = ?, status = 'Approved', approved_date = NOW()
            WHERE evaluation_id = ?");
        while ($prior = $prior_members->fetch_assoc()) {
            $prior_eval_id = (int) $prior['evaluation_id'];
            $prior_total = calculateEvalTotal((float) $prior['kra_subtotal'], $score, $kra_weight, $behavior_weight);
            $prior_level = getPerformanceLevel($prior_total);
            $update_prior->bind_param('ddsi', $score, $prior_total, $prior_level, $prior_eval_id);
            $update_prior->execute();
        }
        $update_prior->close();

        $update_prior_packages = $conn->prepare("UPDATE evaluation_packages SET shared_behavior_score = ?
            WHERE department_id = ? AND template_id = ? AND period_start = ? AND period_end = ?
              AND status = 'Approved and Applied' AND evaluation_type NOT IN ('Initial', 'Final')");
        $update_prior_packages->bind_param('diiss', $score, $department_id, $template_id, $package['period_start'], $package['period_end']);
        $update_prior_packages->execute();
        $update_prior_packages->close();

        $prior_packages = $conn->query("SELECT DISTINCT package_id FROM evaluation_packages
            WHERE department_id = $department_id AND template_id = $template_id
              AND period_start = '$period_start' AND period_end = '$period_end'
              AND status = 'Approved and Applied' AND evaluation_type NOT IN ('Initial', 'Final') AND package_id <> $package_id");
        $audit_prior = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, action, remarks)
            VALUES (?, 'PROGRESSIVE_SHARED_SCORE_UPDATED', ?)");
        $audit_remark = "A later cohort evaluation review finalized. Progressive shared behavior score updated to $score and applied to this review's finalized evaluations.";
        while ($prior_package = $prior_packages->fetch_assoc()) {
            $prior_package_id = (int) $prior_package['package_id'];
            $audit_prior->bind_param('is', $prior_package_id, $audit_remark);
            $audit_prior->execute();
        }
        $audit_prior->close();
    }

    $conn->query("UPDATE evaluation_package_members SET member_status = 'Catchup Complete' WHERE package_id = $package_id AND member_status = 'Catchup Endorsed'");
    return true;
}

/**
 * Notify all HR Personnel (Admin, HR Manager, HR Supervisor, HR Staff) 
 * when an evaluation package reaches the final stage and takes effect across the entire HR system.
 */
function notifyHRPersonnelPackageFinalized($conn, $package_id, $department_name = null, $template_name = null)
{
    $package_id = (int) $package_id;
    if ($package_id <= 0) return 0;

    if (empty($department_name) || empty($template_name)) {
        $p_stmt = $conn->prepare("SELECT d.department_name, et.template_name 
            FROM evaluation_packages ep
            LEFT JOIN departments d ON d.department_id = ep.department_id
            LEFT JOIN evaluation_templates et ON et.template_id = ep.template_id
            WHERE ep.package_id = ? LIMIT 1");
        $p_stmt->bind_param('i', $package_id);
        $p_stmt->execute();
        $p_row = $p_stmt->get_result()->fetch_assoc();
        $p_stmt->close();
        if ($p_row) {
            $department_name = $p_row['department_name'] ?? 'Department';
            $template_name   = $p_row['template_name'] ?? 'Evaluation';
        }
    }

    $dept_label = !empty($department_name) ? $department_name : 'Department';
    $tmpl_label = !empty($template_name) ? $template_name : 'Evaluation';

    // Count members in this package
    $m_count_stmt = $conn->prepare("SELECT COUNT(*) AS c FROM evaluation_package_members WHERE package_id = ?");
    $m_count_stmt->bind_param('i', $package_id);
    $m_count_stmt->execute();
    $m_count = (int)($m_count_stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $m_count_stmt->close();
    $type_row = $conn->query("SELECT evaluation_type FROM evaluation_packages WHERE package_id = $package_id LIMIT 1")->fetch_assoc();
    $is_probationary = in_array($type_row['evaluation_type'] ?? '', ['Initial', 'Final'], true);
    $members_text = $m_count > 0 ? " ($m_count team members)" : "";

    $notif_title = $is_probationary ? 'Probationary Evaluation Finalized' : 'Evaluation Review Finalized & In Effect';
    $notif_body = $is_probationary
        ? "The $dept_label ($tmpl_label) probationary evaluation has completed HR Manager approval. Its individual KRA and Core Values results are now final."
        : "The $dept_label ($tmpl_label) evaluation review has completed Board approval and is now locked and applied.$members_text Final appraisals and shared behavior scores are now active across the system.";

    $notified_count = 0;
    // Fetch all active HR Personnel & Admin users
    $hr_query = $conn->query("SELECT user_id, role FROM users WHERE role IN ('Admin', 'HR Manager', 'HR Supervisor', 'HR Staff') AND is_active = 1");
    if ($hr_query) {
        while ($hr_user = $hr_query->fetch_assoc()) {
            $hr_uid = (int)$hr_user['user_id'];
            $hr_role = $hr_user['role'] ?? '';
            
            // Context-appropriate landing page for each HR role
            $link = match($hr_role) {
                'HR Manager'    => BASE_URL . '/manager/evaluation-history.php',
                'HR Supervisor' => BASE_URL . '/supervisor/evaluation-history.php',
                'HR Staff'      => BASE_URL . '/staff/evaluation-history.php',
                'Admin'         => BASE_URL . '/admin/audit-trail.php',
                default         => BASE_URL . '/employee/team-evaluation-history.php'
            };

            createNotification($conn, $hr_uid, $notif_title, $notif_body, $link);
            $notified_count++;
        }
    }
    return $notified_count;
}

/**
 * Keep unacted governance steps aligned with the currently active
 * Board / Audit authorized users. Already acted steps are left unchanged.
 */
function ensureOrganizationPackageGovernanceSteps($conn, $package_id)
{
    $package_id = (int) $package_id;
    if ($package_id <= 0) return false;

    // Fetch package department for Division VP lookup.
    $pkg = $conn->query("SELECT department_id, current_step_order, status, evaluation_type FROM evaluation_packages WHERE package_id = $package_id")->fetch_assoc();
    if (in_array($pkg['evaluation_type'] ?? '', ['Initial', 'Final'], true)) return true;
    $package_department_id = $pkg ? (int)($pkg['department_id'] ?? 0) : 0;

    // 0. Clean up any invalid steps placed AFTER Board of Directors (Board is always the final step).
    $board_step = $conn->query("SELECT step_order, action_status FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%Board%' LIMIT 1")->fetch_assoc();
    if ($board_step) {
        $board_order = (int) $board_step['step_order'];
        $conn->query("DELETE FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_order > $board_order");

        // If Board of Directors is already approved, finalize the package immediately.
        if (($board_step['action_status'] ?? '') === 'Approved') {
            applyOrganizationPackageResults($conn, $package_id);
            $conn->query("UPDATE evaluation_packages SET status = 'Approved and Applied', current_step_order = NULL WHERE package_id = $package_id");
            notifyHRPersonnelPackageFinalized($conn, $package_id);
            return true;
        }
    }

    // Check if the department's designated Division VP is already an internal hierarchy reviewer in the route.
    if ($package_department_id > 0) {
        $div_vp = getDepartmentDesignatedOfficial($conn, 'Division VP', $package_department_id);
        if ($div_vp) {
            $vp_user_id = (int)($div_vp['user_id'] ?? 0);
            $vp_emp_id  = !empty($div_vp['employee_id']) ? (int)$div_vp['employee_id'] : 0;

            $internal_vp_count = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps 
                WHERE package_id = $package_id 
                  AND step_type = 'Review'
                  AND (($vp_user_id > 0 AND reviewer_user_id = $vp_user_id) OR ($vp_emp_id > 0 AND reviewer_employee_id = $vp_emp_id))")->fetch_assoc()['c'] ?? 0);

            if ($internal_vp_count > 0) {
                // Remove only a future, unacted duplicate and close its route-order gap.
                $duplicate_steps = $conn->query("SELECT step_order
                    FROM evaluation_package_route_steps
                    WHERE package_id = $package_id
                      AND step_label LIKE 'Division VP Review%'
                      AND action_status = 'Waiting'
                      AND step_order > " . (int)($pkg['current_step_order'] ?? 0) . "
                    ORDER BY step_order DESC");
                if ($duplicate_steps) {
                    while ($duplicate = $duplicate_steps->fetch_assoc()) {
                        $duplicate_order = (int)$duplicate['step_order'];
                        $conn->query("DELETE FROM evaluation_package_route_steps
                            WHERE package_id = $package_id AND step_order = $duplicate_order");
                    }
                    $duplicate_steps->free();
                }
            }
        }
    }

    // 1. Get current max step_order
    $res = $conn->query("SELECT MAX(step_order) AS max_order FROM evaluation_package_route_steps WHERE package_id = $package_id");
    $max_order = (int)($res->fetch_assoc()['max_order'] ?? 0);

    // 2. Append Division VP step only if configured for this department, not already in chain,
    // and only if global governance steps (President, Audit, Board) have not been appended yet.
    $has_gov_pres = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%President%'")->fetch_assoc()['c'] ?? 0);
    if ($package_department_id > 0 && !$has_gov_pres) {
        $div_vp = getDepartmentDesignatedOfficial($conn, 'Division VP', $package_department_id);
        if ($div_vp) {
            $vp_user_id = (int)($div_vp['user_id'] ?? 0);
            $vp_emp_id  = !empty($div_vp['employee_id']) ? (int)$div_vp['employee_id'] : 0;
            $has_vp_step = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps 
                WHERE package_id = $package_id 
                  AND (step_label LIKE 'Division VP%' OR ($vp_user_id > 0 AND reviewer_user_id = $vp_user_id) OR ($vp_emp_id > 0 AND reviewer_employee_id = $vp_emp_id))")->fetch_assoc()['c'] ?? 0);

            if (!$has_vp_step) {
                $max_order++;
                $new_order = appendOrganizationGovernanceRouteStep($conn, $package_id, $max_order, 'Division VP', 'Division VP Review — ' . $div_vp['job_title'], $package_department_id);
                if ($new_order > $max_order) $max_order = $new_order - 1;
            }
        }
    }

    // 3. Append President step if missing.
    $has_president = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%President%'")->fetch_assoc()['c'] ?? 0);
    if (!$has_president) {
        $max_order++;
        $new_order = appendOrganizationGovernanceRouteStep($conn, $package_id, $max_order, 'President', 'Executive Approval — President & CEO');
        if ($new_order > $max_order) $max_order = $new_order - 1;
    }

    // 4. Append Audit Committee step if missing.
    $has_audit = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%Audit%'")->fetch_assoc()['c'] ?? 0);
    if (!$has_audit) {
        $max_order++;
        $new_order = appendOrganizationGovernanceRouteStep($conn, $package_id, $max_order, 'Audit Committee', 'Audit Committee approval');
        if ($new_order > $max_order) $max_order = $new_order - 1;
    }

    // 5. Append Board of Directors step if missing.
    $has_board = (int)($conn->query("SELECT COUNT(*) AS c FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_label LIKE '%Board%'")->fetch_assoc()['c'] ?? 0);
    if (!$has_board) {
        $max_order++;
        appendOrganizationGovernanceRouteStep($conn, $package_id, $max_order, 'Board of Directors', 'Board of Directors approval');
    }

    normalizeOrganizationPackageRouteOrders($conn, $package_id);
    $current_order_result = $conn->query("SELECT current_step_order FROM evaluation_packages WHERE package_id = $package_id");
    if ($current_order_result && $pkg) {
        $pkg['current_step_order'] = $current_order_result->fetch_assoc()['current_step_order'] ?? $pkg['current_step_order'];
        $current_order_result->free();
    }

    // 6. Advance step if previous step was approved but next step was stuck in Waiting.
    if ($pkg) {
        $curr_order = (int)($pkg['current_step_order'] ?? 0);
        if ($curr_order > 0) {
            $curr_step = $conn->query("SELECT action_status FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_order = $curr_order")->fetch_assoc();
            if ($curr_step && $curr_step['action_status'] === 'Approved') {
                $next_order = $curr_order + 1;
                $next_step = $conn->query("SELECT package_route_step_id, step_label, step_type, action_status FROM evaluation_package_route_steps WHERE package_id = $package_id AND step_order = $next_order")->fetch_assoc();
                if ($next_step && $next_step['action_status'] === 'Waiting') {
                    $conn->query("UPDATE evaluation_package_route_steps SET action_status = 'Pending' WHERE package_route_step_id = " . (int)$next_step['package_route_step_id']);
                    $new_status = getOrganizationPackageStatusForStep($next_step);
                    $conn->query("UPDATE evaluation_packages SET current_step_order = $next_order, status = '$new_status' WHERE package_id = $package_id");
                }
            }
        }
    }
    return true;
}

function syncPendingOrganizationPackageGovernanceApprovers($conn)
{
    if (!ensureOrganizationEvaluationPackageSchema($conn)) return 0;

    // Automatically append missing governance route steps for all active packages
    $active_pkgs = $conn->query("SELECT package_id FROM evaluation_packages WHERE status NOT IN ('Approved and Applied', 'Cancelled')");
    if ($active_pkgs) {
        while ($pkg = $active_pkgs->fetch_assoc()) {
            ensureOrganizationPackageGovernanceSteps($conn, (int)$pkg['package_id']);
        }
    }

    $updated = 0;

    // Sync company-wide governance roles (Board, Audit, President) — department_id IS NULL.
    $global_groups = [
        'Board of Directors' => [
            'label_match' => 'Board of Directors approval',
            'notify_title' => 'Board approval assignment updated',
            'notify_body'  => 'You are now the Board of Directors approver for a team evaluation review.',
        ],
        'Audit Committee' => [
            'label_match' => 'Audit Committee approval',
            'notify_title' => 'Audit approval assignment updated',
            'notify_body'  => 'You are now the Audit Committee approver for a team evaluation review.',
        ],
        'President' => [
            'label_match' => 'Executive Approval — President & CEO',
            'notify_title' => 'Executive approval assignment updated',
            'notify_body'  => 'You are now the President & CEO approver for a team evaluation review.',
        ],
    ];

    foreach ($global_groups as $governance_type => $meta) {
        // Look up by employee_id first (new architecture), fallback to user_id join
        $approver_stmt = $conn->prepare("
            SELECT ega.employee_id, ega.user_id,
                   COALESCE(ega.user_id, u2.user_id) AS resolved_user_id,
                   COALESCE(ega.employee_id, u2.employee_id) AS resolved_employee_id
            FROM evaluation_governance_approvers ega
            LEFT JOIN users u2 ON u2.employee_id = ega.employee_id AND u2.is_active = 1 AND u2.deleted_at IS NULL
            WHERE ega.governance_type = ? AND ega.department_id IS NULL AND ega.is_active = 1
            ORDER BY ega.governance_approver_id LIMIT 1");
        $approver_stmt->bind_param('s', $governance_type);
        $approver_stmt->execute();
        $approver = $approver_stmt->get_result()->fetch_assoc();
        $approver_stmt->close();
        if (!$approver) continue;

        $user_id     = !empty($approver['resolved_user_id'])     ? (int) $approver['resolved_user_id']     : null;
        $employee_id = !empty($approver['resolved_employee_id']) ? (int) $approver['resolved_employee_id'] : null;
        if (!$user_id && !$employee_id) continue; // No account provisioned yet

        $label = $meta['label_match'];
        $steps_stmt = $conn->prepare("SELECT rs.package_route_step_id, rs.package_id
            FROM evaluation_package_route_steps rs
            JOIN evaluation_packages ep ON ep.package_id = rs.package_id
            WHERE rs.step_type = 'Governance'
              AND rs.step_label = ?
              AND rs.action_status IN ('Waiting', 'Pending')
              AND ep.status <> 'Approved and Applied'
              AND (rs.reviewer_employee_id IS NULL OR rs.reviewer_employee_id <> ?)");
        $steps_stmt->bind_param('si', $label, $employee_id);
        $steps_stmt->execute();
        $steps = $steps_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $steps_stmt->close();
        if (!$steps) continue;

        $update = $conn->prepare('UPDATE evaluation_package_route_steps SET reviewer_user_id = ?, reviewer_employee_id = ? WHERE package_route_step_id = ?');
        foreach ($steps as $step) {
            $step_id = (int) $step['package_route_step_id'];
            $update->bind_param('iii', $user_id, $employee_id, $step_id);
            $update->execute();
            if ($update->affected_rows > 0) {
                $updated++;
                if ($user_id) {
                    createNotification($conn, $user_id, $meta['notify_title'], $meta['notify_body'], BASE_URL . '/employee/team-evaluation-packages.php');
                }
            }
        }
        $update->close();
    }


    // Sync Division VP steps — one approver per department.
    $vp_stmt = $conn->query("SELECT DISTINCT ega.department_id FROM evaluation_governance_approvers ega WHERE ega.governance_type = 'Division VP' AND ega.is_active = 1 AND ega.department_id IS NOT NULL");
    if ($vp_stmt) {
        while ($vp_dept = $vp_stmt->fetch_assoc()) {
            $dept_id = (int) $vp_dept['department_id'];
            $official = getDepartmentDesignatedOfficial($conn, 'Division VP', $dept_id);
            if (!$official) continue;
            $user_id    = (int) $official['user_id'];
            $employee_id = !empty($official['employee_id']) ? (int) $official['employee_id'] : null;

            $steps_stmt = $conn->prepare("SELECT rs.package_route_step_id
                FROM evaluation_package_route_steps rs
                JOIN evaluation_packages ep ON ep.package_id = rs.package_id
                WHERE rs.step_type = 'Governance'
                  AND rs.step_label LIKE 'Division VP Review%'
                  AND ep.department_id = ?
                  AND rs.action_status IN ('Waiting', 'Pending')
                  AND ep.status <> 'Approved and Applied'
                  AND (rs.reviewer_user_id IS NULL OR rs.reviewer_user_id <> ?)");
            $steps_stmt->bind_param('ii', $dept_id, $user_id);
            $steps_stmt->execute();
            $steps = $steps_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $steps_stmt->close();
            if (!$steps) continue;

            $update = $conn->prepare('UPDATE evaluation_package_route_steps SET reviewer_user_id = ?, reviewer_employee_id = ? WHERE package_route_step_id = ?');
            foreach ($steps as $step) {
                $step_id = (int) $step['package_route_step_id'];
                $update->bind_param('iii', $user_id, $employee_id, $step_id);
                $update->execute();
                if ($update->affected_rows > 0) {
                    $updated++;
                    createNotification($conn, $user_id, 'Division VP approval assignment updated', 'You are now the Division VP approver for a department evaluation review.', BASE_URL . '/employee/team-evaluation-packages.php');
                }
            }
            $update->close();
        }
    }

    return $updated;
}

/** @deprecated Use syncPendingOrganizationPackageGovernanceApprovers() */
function syncPendingOrganizationPackageBoardApprover($conn)
{
    return syncPendingOrganizationPackageGovernanceApprovers($conn);
}



/**

 * Get employee's supervisor (immediate head) based on reports_to

 */

function getHRDirectReportByPosition($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return ['is_hr_employee' => false, 'supervisor' => null];
    }

    $employee_stmt = $conn->prepare("
        SELECT e.job_title_id, e.department_id, e.rank_category_id, e.employment_status,
               e.is_active, e.deleted_at,
               d.department_name, d.is_active AS department_is_active
        FROM employees e
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE e.employee_id = ?
        LIMIT 1
    ");
    $employee_stmt->bind_param("i", $employee_id);
    $employee_stmt->execute();
    $employee = $employee_stmt->get_result()->fetch_assoc();
    $employee_stmt->close();

    if (!$employee || $employee['department_name'] !== 'Human Resources') {
        return ['is_hr_employee' => false, 'supervisor' => null];
    }

    if ((int)$employee['is_active'] !== 1
        || $employee['deleted_at'] !== null
        || (int)$employee['department_is_active'] !== 1
        || !in_array($employee['employment_status'], ['OJT', 'Probationary', 'Project Based', 'Regular', 'Trainee'], true)
        || empty($employee['job_title_id'])) {
        return ['is_hr_employee' => true, 'supervisor' => null];
    }

    $position_stmt = $conn->prepare("
        SELECT parent.job_title_id, parent.department_id, parent.rank_category_id, parent.job_title
        FROM job_titles child
        JOIN job_titles parent ON parent.job_title_id = child.reports_to
        WHERE child.job_title_id = ?
          AND child.department_id = ?
          AND child.rank_category_id = ?
          AND child.is_active = 1
          AND parent.is_active = 1
        LIMIT 1
    ");
    $position_stmt->bind_param("iii", $employee['job_title_id'], $employee['department_id'], $employee['rank_category_id']);
    $position_stmt->execute();
    $reporting_position = $position_stmt->get_result()->fetch_assoc();
    $position_stmt->close();

    if (!$reporting_position) {
        return ['is_hr_employee' => true, 'supervisor' => null];
    }

    $reporting_position_id = (int)$reporting_position['job_title_id'];
    $reporting_department_id = (int)$reporting_position['department_id'];
    $reporting_rank_id = (int)$reporting_position['rank_category_id'];
    $employee_department_id = (int)$employee['department_id'];

    if ($reporting_position['job_title'] === 'HR Supervisor I' && $reporting_rank_id === 4) {
        $actingPosition = effectiveHRSupervisorPosition($conn, $reporting_position_id, $reporting_department_id);
        $supervisor = annualQuery($conn, "SELECT e.employee_id AS supervisor_employee_id, e.employee_id AS reports_to,
                e.first_name,e.last_name,e.job_title,e.rank_category_id,u.user_id,u.full_name,u.email
            FROM employees e JOIN users u ON u.employee_id=e.employee_id
            WHERE e.job_title_id=? AND e.department_id=? AND e.employee_id<>?
              AND e.rank_category_id=4 AND e.employment_status='Regular' AND e.is_active=1 AND e.deleted_at IS NULL
              AND u.role='HR Supervisor' AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
            ORDER BY e.employee_id,u.user_id LIMIT 1", [$actingPosition,$reporting_department_id,$employee_id])[0] ?? null;
        return ['is_hr_employee'=>true, 'supervisor'=>$supervisor];
    }

    // Keep the configured parent position primary; use Position I first if that position has no active holder.
    $supervisor_stmt = $conn->prepare("
        SELECT e.employee_id AS supervisor_employee_id,
               e.employee_id AS reports_to,
               e.first_name, e.last_name, e.job_title, e.rank_category_id,
               u.user_id, u.full_name, u.email
        FROM employees e
        JOIN job_titles jt ON jt.job_title_id = e.job_title_id AND jt.is_active = 1
        JOIN departments d ON d.department_id = e.department_id AND d.is_active = 1
        LEFT JOIN users u ON u.employee_id = e.employee_id
                         AND u.is_active = 1
                         AND u.deleted_at IS NULL
        WHERE e.employee_id != ?
          AND e.is_active = 1
          AND e.deleted_at IS NULL
          AND e.employment_status IN ('OJT', 'Probationary', 'Project Based', 'Regular', 'Trainee')
          AND e.department_id = jt.department_id
          AND e.rank_category_id = jt.rank_category_id
          AND (
                e.job_title_id = ?
                OR (
                    ? = ?
                    AND jt.department_id = ?
                    AND jt.rank_category_id = ?
                )
          )
        ORDER BY (e.job_title_id = ?) DESC,
                 (jt.job_title REGEXP ' I$') DESC,
                 jt.job_title,
                 e.employee_id
        LIMIT 1
    ");
    $supervisor_stmt->bind_param(
        "iiiiiii",
        $employee_id,
        $reporting_position_id,
        $employee_department_id,
        $reporting_department_id,
        $employee_department_id,
        $reporting_rank_id,
        $reporting_position_id
    );
    $supervisor_stmt->execute();
    $supervisor = $supervisor_stmt->get_result()->fetch_assoc();
    $supervisor_stmt->close();

    return ['is_hr_employee' => true, 'supervisor' => $supervisor ?: null];
}

function getHRDepartmentManager($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    $stmt = $conn->prepare("
        SELECT e.rank_category_id, d.department_name
        FROM employees e
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE e.employee_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$employee || $employee['department_name'] !== 'Human Resources') {
        return ['is_hr_employee' => false, 'manager' => null];
    }

    if ((int)$employee['rank_category_id'] === 3) {
        return ['is_hr_employee' => true, 'manager' => null];
    }

    $reporting_line = getHRDirectReportByPosition($conn, $employee_id);
    $manager = $reporting_line['supervisor'];
    if (!$manager) {
        return ['is_hr_employee' => true, 'manager' => null];
    }

    if ((int)$manager['rank_category_id'] !== 3) {
        $manager_line = getHRDirectReportByPosition($conn, (int)$manager['supervisor_employee_id']);
        $manager = $manager_line['supervisor'];
    }

    return [
        'is_hr_employee' => true,
        'manager' => $manager && (int)$manager['rank_category_id'] === 3 ? $manager : null
    ];
}

function getEmployeeSupervisor($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return null;
    }

    static $supervisor_cache = [];
    ensureEmployeesReportsTo($conn);

    $hr_reporting_line = getHRDirectReportByPosition($conn, $employee_id);
    if ($hr_reporting_line['is_hr_employee']) {
        return $hr_reporting_line['supervisor'];
    }

    if (array_key_exists($employee_id, $supervisor_cache)) {
        return $supervisor_cache[$employee_id];
    }

    // Get the employee's direct reports_to, branch_id, and department_id
    $emp_stmt = $conn->prepare("SELECT reports_to, branch_id, department_id FROM employees WHERE employee_id = ? LIMIT 1");
    $emp_stmt->bind_param("i", $employee_id);
    $emp_stmt->execute();
    $emp_info = $emp_stmt->get_result()->fetch_assoc();
    $emp_stmt->close();

    if (!$emp_info) {
        return null;
    }

    $reports_to = $emp_info['reports_to'] ? (int) $emp_info['reports_to'] : 0;
    $branch_id = $emp_info['branch_id'] ? (int) $emp_info['branch_id'] : 0;
    $department_id = $emp_info['department_id'] ? (int) $emp_info['department_id'] : 0;
    $supervisor_employee_id = 0;

    if ($reports_to > 0) {
        // Direct supervisor reports_to exists
        // Check if this supervisor is active
        $check_active_stmt = $conn->prepare("SELECT employee_id FROM employees WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL LIMIT 1");
        $check_active_stmt->bind_param("i", $reports_to);
        $check_active_stmt->execute();
        $is_active_res = $check_active_stmt->get_result()->fetch_assoc();
        $check_active_stmt->close();

        if ($is_active_res) {
            $supervisor_employee_id = $reports_to;
        }
    }

    if ($supervisor_employee_id <= 0 && $branch_id > 0) {
        // Step 2: Query the same branch for any active employee with Supervisor rank (rank_category_id = 4)
        // or job title containing "Supervisor"
        $sup_stmt = $conn->prepare("
            SELECT employee_id 
            FROM employees 
            WHERE branch_id = ? 
              AND is_active = 1 
              AND deleted_at IS NULL
              AND employee_id != ?
              AND (? = 0 OR department_id = ?)
              AND (rank_category_id = 4 OR job_title LIKE '%Supervisor%')
            LIMIT 1
        ");
        $sup_stmt->bind_param("iiii", $branch_id, $employee_id, $department_id, $department_id);
        $sup_stmt->execute();
        $sup_res = $sup_stmt->get_result()->fetch_assoc();
        $sup_stmt->close();

        if ($sup_res) {
            $supervisor_employee_id = (int)$sup_res['employee_id'];
        }
    }

    if ($supervisor_employee_id <= 0 && $branch_id > 0) {
        // Step 3: Query the same branch for any active employee with Manager rank (rank_category_id = 3)
        // or job title containing "Manager"
        $mgr_stmt = $conn->prepare("
            SELECT employee_id 
            FROM employees 
            WHERE branch_id = ? 
              AND is_active = 1 
              AND deleted_at IS NULL
              AND employee_id != ?
              AND (? = 0 OR department_id = ?)
              AND (rank_category_id = 3 OR job_title LIKE '%Manager%')
            LIMIT 1
        ");
        $mgr_stmt->bind_param("iiii", $branch_id, $employee_id, $department_id, $department_id);
        $mgr_stmt->execute();
        $mgr_res = $mgr_stmt->get_result()->fetch_assoc();
        $mgr_stmt->close();

        if ($mgr_res) {
            $supervisor_employee_id = (int)$mgr_res['employee_id'];
        }
    }

    if ($supervisor_employee_id > 0) {
        // Fetch full supervisor info, including user account if exists
        $stmt = $conn->prepare("
            SELECT ? as reports_to, s.employee_id as supervisor_employee_id, 
                   s.first_name, s.last_name, s.job_title,
                   u.user_id, u.full_name, u.email
            FROM employees s
            LEFT JOIN users u ON s.employee_id = u.employee_id
            WHERE s.employee_id = ?
            LIMIT 1
        ");
        $stmt->bind_param("ii", $reports_to, $supervisor_employee_id);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $supervisor_cache[$employee_id] = $result ?: null;
        return $supervisor_cache[$employee_id];
    }

    $supervisor_cache[$employee_id] = null;
    return null;
}



/**
 * Returns a GENUINE branch supervisor (rank 4 / job_title LIKE '%Supervisor%') for the employee.
 * Unlike getEmployeeSupervisor(), this function does NOT fall back to a Branch Manager (rank 3).
 * Returns null when no rank-4 supervisor exists in the employee's branch + department.
 *
 * Use this for workflow STATUS decisions (Pending Dept Supervisor vs Pending HR Consolidation).
 * Use getEmployeeSupervisor() for notification routing.
 */
function getDeptSupervisorOfEmployee($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return null;
    }

    $hr_reporting_line = getHRDirectReportByPosition($conn, $employee_id);
    if ($hr_reporting_line['is_hr_employee']) {
        $supervisor = $hr_reporting_line['supervisor'];
        return $supervisor && (int)$supervisor['rank_category_id'] === 4 ? $supervisor : null;
    }

    $stmt = $conn->prepare("SELECT reports_to, branch_id, department_id FROM employees WHERE employee_id = ? LIMIT 1");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $emp_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$emp_info) {
        return null;
    }

    $reports_to    = $emp_info['reports_to']    ? (int)$emp_info['reports_to']    : 0;
    $branch_id     = $emp_info['branch_id']     ? (int)$emp_info['branch_id']     : 0;
    $department_id = $emp_info['department_id'] ? (int)$emp_info['department_id'] : 0;
    $supervisor_employee_id = 0;

    // Step 1: reports_to exists AND the target is genuinely a supervisor (rank 4), not a manager
    if ($reports_to > 0) {
        $chk = $conn->prepare("
            SELECT employee_id FROM employees
            WHERE employee_id = ?
              AND is_active = 1
              AND deleted_at IS NULL
              AND (rank_category_id = 4 OR (job_title LIKE '%Supervisor%' AND job_title NOT LIKE '%Manager%'))
            LIMIT 1
        ");
        $chk->bind_param("i", $reports_to);
        $chk->execute();
        if ($res = $chk->get_result()->fetch_assoc()) {
            $supervisor_employee_id = (int)$res['employee_id'];
        }
        $chk->close();
    }

    // Step 2: Fallback — any active rank-4 in same branch + department
    if ($supervisor_employee_id <= 0 && $branch_id > 0) {
        $sup_stmt = $conn->prepare("
            SELECT employee_id FROM employees
            WHERE branch_id = ?
              AND is_active = 1
              AND deleted_at IS NULL
              AND employee_id != ?
              AND (? = 0 OR department_id = ?)
              AND (rank_category_id = 4 OR (job_title LIKE '%Supervisor%' AND job_title NOT LIKE '%Manager%'))
            LIMIT 1
        ");
        $sup_stmt->bind_param("iiii", $branch_id, $employee_id, $department_id, $department_id);
        $sup_stmt->execute();
        if ($res = $sup_stmt->get_result()->fetch_assoc()) {
            $supervisor_employee_id = (int)$res['employee_id'];
        }
        $sup_stmt->close();
    }

    // No genuine supervisor found — do NOT fall back to a manager
    if ($supervisor_employee_id <= 0) {
        return null;
    }

    $stmt = $conn->prepare("
        SELECT s.employee_id as supervisor_employee_id,
               s.first_name, s.last_name, s.job_title,
               u.user_id, u.full_name, u.email
        FROM employees s
        LEFT JOIN users u ON s.employee_id = u.employee_id
        WHERE s.employee_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $supervisor_employee_id);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $result ?: null;
}



/**

 * Notify supervisor that subordinate submitted self-rating

 */

function notifySupervisorOfSelfRating($conn, $employee_id, $evaluation_id)
{
    $employee_id = (int)$employee_id;
    $evaluation_id = (int)$evaluation_id;

    // Fetch evaluation status
    $status_stmt = $conn->prepare("SELECT status FROM evaluations WHERE evaluation_id = ? LIMIT 1");
    $status_stmt->bind_param("i", $evaluation_id);
    $status_stmt->execute();
    $status_row = $status_stmt->get_result()->fetch_assoc();
    $status_stmt->close();

    if (!$status_row) {
        return false;
    }
    $status = $status_row['status'];

    // If the evaluation status is NOT pending supervisor approval, do not notify local department supervisors
    if (!in_array($status, ['Pending Dept Supervisor', 'Pending Supervisor'])) {
        return false;
    }

    // Get employee details
    $emp_stmt = $conn->prepare("SELECT reports_to, branch_id, department_id, rank_category_id FROM employees WHERE employee_id = ? LIMIT 1");
    $emp_stmt->bind_param("i", $employee_id);
    $emp_stmt->execute();
    $emp_info = $emp_stmt->get_result()->fetch_assoc();
    $emp_stmt->close();

    if (!$emp_info) {
        return false;
    }

    $reports_to = $emp_info['reports_to'] ? (int) $emp_info['reports_to'] : 0;
    $branch_id = $emp_info['branch_id'] ? (int) $emp_info['branch_id'] : 0;
    $department_id = $emp_info['department_id'] ? (int) $emp_info['department_id'] : 0;
    $rank_category_id = $emp_info['rank_category_id'] ? (int) $emp_info['rank_category_id'] : 0;
    $hr_reporting_line = getHRDirectReportByPosition($conn, $employee_id);

    // Check if the direct supervisor (reports_to) is active
    $is_reports_to_active = false;
    if ($reports_to > 0) {
        $check_stmt = $conn->prepare("SELECT employee_id FROM employees WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL LIMIT 1");
        $check_stmt->bind_param("i", $reports_to);
        $check_stmt->execute();
        $is_reports_to_active = (bool)$check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();
    }

    if ($hr_reporting_line['is_hr_employee']) {
        $supervisor_employee_id = (int)($hr_reporting_line['supervisor']['supervisor_employee_id'] ?? 0);
        $query = "
            SELECT DISTINCT u.user_id
            FROM users u
            JOIN employees s ON u.employee_id = s.employee_id
            WHERE s.employee_id = ?
              AND s.is_active = 1
              AND s.deleted_at IS NULL
              AND u.is_active = 1
              AND u.deleted_at IS NULL
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $supervisor_employee_id);
    // For Rank & File (rank 5), we always broadcast to all active supervisors in the same branch and department.
    } elseif ($rank_category_id === 5) {
        $query = "
            SELECT DISTINCT u.user_id
            FROM users u
            JOIN employees s ON u.employee_id = s.employee_id
            WHERE s.is_active = 1 
              AND s.deleted_at IS NULL
              AND s.branch_id = ? 
              AND s.department_id = ? 
              AND s.employee_id != ?
              AND (s.rank_category_id = 4 OR (s.job_title LIKE '%Supervisor%' AND s.job_title NOT LIKE '%Manager%'))
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("iii", $branch_id, $department_id, $employee_id);
    } else {
        // For non-R&F roles, notify direct active supervisor if they exist, else broadcast.
        if ($is_reports_to_active) {
            $query = "
                SELECT DISTINCT u.user_id
                FROM users u
                JOIN employees s ON u.employee_id = s.employee_id
                WHERE s.is_active = 1 
                  AND s.deleted_at IS NULL
                  AND s.employee_id = ?
            ";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("i", $reports_to);
        } else {
            $query = "
                SELECT DISTINCT u.user_id
                FROM users u
                JOIN employees s ON u.employee_id = s.employee_id
                WHERE s.is_active = 1 
                  AND s.deleted_at IS NULL
                  AND s.branch_id = ? 
                  AND s.department_id = ? 
                  AND s.employee_id != ?
                  AND (s.rank_category_id IN (3, 4) OR s.job_title LIKE '%Supervisor%' OR s.job_title LIKE '%Manager%')
            ";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("iii", $branch_id, $department_id, $employee_id);
        }
    }

    $stmt->execute();
    $result = $stmt->get_result();
    
    $notified = false;
    $employee_name = getEmployeeNameById($conn, $employee_id);

    while ($row = $result->fetch_assoc()) {
        $supervisor_user_id = (int)$row['user_id'];
        
        $role_stmt = $conn->prepare("SELECT role FROM users WHERE user_id = ? LIMIT 1");
        $role_stmt->bind_param("i", $supervisor_user_id);
        $role_stmt->execute();
        $user_role_row = $role_stmt->get_result()->fetch_assoc();
        $role_stmt->close();
        $user_role = $user_role_row['role'] ?? 'Employee';

        if ($user_role === 'HR Supervisor') {
            $title = 'Employee Self-Rating Submitted';
            $msg = $employee_name . ' submitted a self-rating for review.';
            $link = BASE_URL . '/supervisor/pending-endorsements.php';
        } elseif ($user_role === 'HR Manager') {
            $title = 'Employee Self-Rating Submitted';
            $msg = $employee_name . ' submitted a self-rating for review.';
            $link = BASE_URL . '/manager/pending-approvals.php';
        } else {
            $title = 'Self-Rating Pending Confirmation';
            $msg = $employee_name . ' submitted a self-rating awaiting your confirmation.';
            $link = BASE_URL . '/employee/team-evaluation-packages.php';
        }

        createNotification(
            $conn,
            $supervisor_user_id,
            $title,
            $msg,
            $link
        );
        $notified = true;
    }
    $stmt->close();

    return $notified;
}



/**

 * Check if user is supervisor of specific employee

 */

function isSupervisorOfEmployee($conn, $supervisor_user_id, $employee_id)
{
    $supervisor_user_id = (int) $supervisor_user_id;
    $employee_id = (int) $employee_id;

    // Get the supervisor details
    $stmt = $conn->prepare("
        SELECT e.employee_id, e.branch_id, e.department_id, e.rank_category_id, e.job_title
        FROM users u
        JOIN employees e ON u.employee_id = e.employee_id
        WHERE u.user_id = ? AND e.is_active = 1 AND e.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->bind_param("i", $supervisor_user_id);
    $stmt->execute();
    $supervisor = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$supervisor) {
        return false;
    }

    $supervisor_employee_id = (int)$supervisor['employee_id'];
    $hr_reporting_line = getHRDirectReportByPosition($conn, $employee_id);
    if ($hr_reporting_line['is_hr_employee']) {
        return $hr_reporting_line['supervisor']
            && (int)$hr_reporting_line['supervisor']['supervisor_employee_id'] === $supervisor_employee_id;
    }

    // Get employee details
    $stmt = $conn->prepare("SELECT reports_to, branch_id, department_id, rank_category_id FROM employees WHERE employee_id = ? LIMIT 1");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$employee) {
        return false;
    }

    // Special rule for Branch Manager self-rating: reviewed by a Branch Supervisor (rank 4) in the same branch
    if ((int)$employee['rank_category_id'] === 3 && (int)$supervisor['rank_category_id'] === 4 && (int)$supervisor['branch_id'] === (int)$employee['branch_id']) {
        return true;
    }

    $reports_to = $employee['reports_to'] ? (int)$employee['reports_to'] : 0;
    if ($reports_to > 0 && $reports_to === $supervisor_employee_id) {
        return true;
    }

    // Check same branch/department supervisor or manager
    if ((int)$supervisor['branch_id'] === (int)$employee['branch_id'] && 
        (int)$supervisor['department_id'] === (int)$employee['department_id'] &&
        $supervisor_employee_id !== $employee_id) {
        
        $rank_cat = (int)$supervisor['rank_category_id'];
        $job_title = $supervisor['job_title'];
        if ($rank_cat === 3 || $rank_cat === 4 || 
            stripos($job_title, 'Supervisor') !== false || 
            stripos($job_title, 'Manager') !== false) {
            return true;
        }
    }

    // Fallback to the default getEmployeeSupervisor matching logic
    $fallback_sup = getEmployeeSupervisor($conn, $employee_id);
    if ($fallback_sup && (int)$fallback_sup['supervisor_employee_id'] === $supervisor_employee_id) {
        return true;
    }

    return false;
}

/**
 * Recalculate evaluation scores (KRA subtotal, Behavior average, total score, performance level)
 * after a supervisor or manager override.
 */
function recalculateEvaluationScores($conn, $evaluation_id)
{
    $evaluation_id = (int)$evaluation_id;

    // Fetch the evaluation details (template weight splits)
    $eval_q = $conn->query("SELECT ev.*, et.kra_weight, et.behavior_weight 
                            FROM evaluations ev 
                            LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id 
                            WHERE ev.evaluation_id = $evaluation_id");
    
    if (!$eval_q || $eval_q->num_rows === 0) {
        return false;
    }
    
    $eval = $eval_q->fetch_assoc();
    if (($eval['evaluation_type'] ?? '') === 'Annual' && annualUsesPeerWorkflow($conn,$evaluation_id)) return false;
    if (($eval['evaluation_type'] ?? '') === 'Quarterly' && quarterlyUsesPeerWorkflow($conn,$evaluation_id)) return false;
    $kra_weight_pct = (float)($eval['kra_weight'] ?? 80);
    $beh_weight_pct = (float)($eval['behavior_weight'] ?? 20);
    if (in_array($eval['evaluation_type'] ?? '', ['Initial', 'Final'], true)) {
        $kra_weight_pct = 80;
        $beh_weight_pct = 20;
    }

    // Fetch all scores for this evaluation
    $scores_q = $conn->query("SELECT es.*, ec.section, ec.weight 
                              FROM evaluation_scores es 
                              JOIN evaluation_criteria ec ON es.criterion_id = ec.criterion_id 
                              WHERE es.evaluation_id = $evaluation_id");

    $kra_subtotal = 0;
    $beh_total = 0;
    $beh_count = 0;

    while ($row = $scores_q->fetch_assoc()) {
        $score_id = (int)$row['score_id'];
        
        // Hierarchy of scores: HR Manager Override > HR Supervisor Override > Dept Manager Override > Original Score
        $effective_score = $row['score_value'];
        if ($row['dept_manager_override_score'] !== null) {
            $effective_score = (float)$row['dept_manager_override_score'];
        }
        if ($row['supervisor_override_score'] !== null) {
            $effective_score = (float)$row['supervisor_override_score'];
        }
        if ($row['manager_override_score'] !== null) {
            $effective_score = (float)$row['manager_override_score'];
        }

        // Keep database up-to-date with active weighted score
        if ($row['section'] === 'KRA') {
            $weight = (float)$row['weight'];
            $weighted = round(($weight / 100) * $effective_score, 2);
            $kra_subtotal += ($weight / 100) * $effective_score;
            
            $conn->query("UPDATE evaluation_scores SET weighted_score = $weighted WHERE score_id = $score_id");
        } else {
            $beh_total += $effective_score;
            $beh_count++;
            
            $conn->query("UPDATE evaluation_scores SET weighted_score = $effective_score WHERE score_id = $score_id");
        }
    }

    $kra_subtotal = round($kra_subtotal, 2);
    $behavior_average = $beh_count > 0 ? round($beh_total / $beh_count, 2) : 0;

    // Recalculate overall score
    $total_score = calculateEvalTotal($kra_subtotal, $behavior_average, $kra_weight_pct, $beh_weight_pct);
    $performance_level = getPerformanceLevel($total_score);

    // Update main evaluations table
    $stmt = $conn->prepare("UPDATE evaluations SET kra_subtotal = ?, behavior_average = ?, total_score = ?, performance_level = ?, updated_at = NOW() WHERE evaluation_id = ?");
    $stmt->bind_param("dddsi", $kra_subtotal, $behavior_average, $total_score, $performance_level, $evaluation_id);
    $result = $stmt->execute();
    $stmt->close();

    return $result;
}

/**
 * Get employee's department manager (supervisor of supervisor) based on reports_to
 */
function getDeptManagerOfEmployee($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return null;
    }

    $hr_department_manager = getHRDepartmentManager($conn, $employee_id);
    if ($hr_department_manager['is_hr_employee']) {
        return $hr_department_manager['manager'];
    }

    // Get immediate supervisor (reports_to), branch_id, and rank/job title
    $stmt = $conn->prepare("SELECT reports_to, branch_id, department_id, job_title, rank_category_id FROM employees WHERE employee_id = ? LIMIT 1");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $emp_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$emp_info) {
        return null;
    }

    $reports_to = $emp_info['reports_to'] ? (int)$emp_info['reports_to'] : 0;
    $branch_id = $emp_info['branch_id'] ? (int)$emp_info['branch_id'] : 0;
    $department_id = $emp_info['department_id'] ? (int)$emp_info['department_id'] : 0;
    $job_title = $emp_info['job_title'] ?? '';
    $rank_category_id = (int)($emp_info['rank_category_id'] ?? 0);

    if (($rank_category_id === 4 || stripos($job_title, 'Supervisor') !== false) && $reports_to > 0) {
        $stmt = $conn->prepare("
            SELECT m.reports_to, m.employee_id as supervisor_employee_id,
                   m.first_name, m.last_name, m.job_title, m.rank_category_id,
                   u.user_id, u.full_name, u.email
            FROM employees m
            LEFT JOIN users u ON m.employee_id = u.employee_id AND u.is_active = 1
            WHERE m.employee_id = ?
              AND m.is_active = 1
              AND m.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->bind_param("i", $reports_to);
        $stmt->execute();
        $manager = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($manager && !empty($manager['user_id'])) {
            $m_rank = (int)($manager['rank_category_id'] ?? 0);
            $m_title = $manager['job_title'] ?? '';
            if ($m_rank === 3 || stripos($m_title, 'Manager') !== false) {
                return $manager;
            }
        }
    }

    // 1. Try reports_to chain: employee -> supervisor -> manager
    if ($reports_to > 0) {
        $stmt = $conn->prepare("
            SELECT m.reports_to, m.employee_id as supervisor_employee_id,
                   m.first_name, m.last_name, m.job_title, m.rank_category_id,
                   u.user_id, u.full_name, u.email
            FROM employees s
            JOIN employees m ON s.reports_to = m.employee_id
            LEFT JOIN users u ON m.employee_id = u.employee_id AND u.is_active = 1
            WHERE s.employee_id = ?
              AND s.is_active = 1
              AND s.deleted_at IS NULL
              AND m.is_active = 1
              AND m.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->bind_param("i", $reports_to);
        $stmt->execute();
        $manager = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($manager && !empty($manager['user_id'])) {
            $m_rank = (int)($manager['rank_category_id'] ?? 0);
            $m_title = $manager['job_title'] ?? '';
            if ($m_rank === 3 || stripos($m_title, 'Manager') !== false) {
                return $manager;
            }
        }
    }

    // 2. Fallback to branch-based hierarchy if reports_to chain is not set or doesn't yield a manager
    if ($branch_id > 0) {
        // If the employee is a Manager themselves, they don't have a department manager above them.
        if ($rank_category_id === 3 || stripos($job_title, 'Manager') !== false) {
            return null;
        }

        // Check if there is an active Manager in the same branch
        $mgr_stmt = $conn->prepare("
            SELECT employee_id 
            FROM employees 
            WHERE branch_id = ? 
              AND is_active = 1 
              AND deleted_at IS NULL
              AND employee_id != ?
              AND (? = 0 OR department_id = ?)
              AND (rank_category_id = 3 OR job_title LIKE '%Manager%')
            ORDER BY employee_id ASC
            LIMIT 1
        ");
        $mgr_stmt->bind_param("iiii", $branch_id, $employee_id, $department_id, $department_id);
        $mgr_stmt->execute();
        $mgr_res = $mgr_stmt->get_result()->fetch_assoc();
        $mgr_stmt->close();

        if ($mgr_res) {
            $manager_employee_id = (int)$mgr_res['employee_id'];

            // Return the manager info as the department manager for the employee
            $stmt = $conn->prepare("
                SELECT s.reports_to, s.employee_id as supervisor_employee_id, 
                       s.first_name, s.last_name, s.job_title,
                       u.user_id, u.full_name, u.email
                FROM employees s
                LEFT JOIN users u ON s.employee_id = u.employee_id
                WHERE s.employee_id = ? AND s.is_active = 1 AND s.deleted_at IS NULL
                LIMIT 1
            ");
            $stmt->bind_param("i", $manager_employee_id);
            $stmt->execute();
            $mgr_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $mgr_info;
        }
    }

    return null;
}
/**
 * Get all active department managers of employee (either via reports_to chain or same branch & department fallback)
 */
function getDeptManagersOfEmployee($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return [];
    }

    $hr_department_manager = getHRDepartmentManager($conn, $employee_id);
    if ($hr_department_manager['is_hr_employee']) {
        $manager = $hr_department_manager['manager'];
        return $manager && !empty($manager['user_id']) ? [$manager] : [];
    }

    // Get immediate supervisor (reports_to), branch_id, and rank/job title
    $stmt = $conn->prepare("SELECT reports_to, branch_id, department_id, job_title, rank_category_id FROM employees WHERE employee_id = ? LIMIT 1");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $emp_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$emp_info) {
        return [];
    }

    $reports_to = $emp_info['reports_to'] ? (int)$emp_info['reports_to'] : 0;
    $branch_id = $emp_info['branch_id'] ? (int)$emp_info['branch_id'] : 0;
    $department_id = $emp_info['department_id'] ? (int)$emp_info['department_id'] : 0;
    $job_title = $emp_info['job_title'] ?? '';
    $rank_category_id = (int)($emp_info['rank_category_id'] ?? 0);

    $managers = [];

    // 1. If employee is a supervisor and reports_to is set, get that manager
    if (($rank_category_id === 4 || stripos($job_title, 'Supervisor') !== false) && $reports_to > 0) {
        $stmt = $conn->prepare("
            SELECT m.reports_to, m.employee_id as supervisor_employee_id,
                   m.first_name, m.last_name, m.job_title,
                   u.user_id, u.full_name, u.email
            FROM employees m
            LEFT JOIN users u ON m.employee_id = u.employee_id AND u.is_active = 1
            WHERE m.employee_id = ?
              AND m.is_active = 1
              AND m.deleted_at IS NULL
        ");
        $stmt->bind_param("i", $reports_to);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['user_id'])) {
                $managers[$row['user_id']] = $row;
            }
        }
        $stmt->close();
    }

    // 2. Try reports_to chain: employee -> supervisor -> manager
    if ($reports_to > 0) {
        $stmt = $conn->prepare("
            SELECT m.reports_to, m.employee_id as supervisor_employee_id,
                   m.first_name, m.last_name, m.job_title,
                   u.user_id, u.full_name, u.email
            FROM employees s
            JOIN employees m ON s.reports_to = m.employee_id
            LEFT JOIN users u ON m.employee_id = u.employee_id AND u.is_active = 1
            WHERE s.employee_id = ?
              AND s.is_active = 1
              AND s.deleted_at IS NULL
              AND m.is_active = 1
              AND m.deleted_at IS NULL
        ");
        $stmt->bind_param("i", $reports_to);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['user_id'])) {
                $managers[$row['user_id']] = $row;
            }
        }
        $stmt->close();
    }

    // 3. Fallback to branch-based hierarchy if reports_to chain is not set or doesn't yield a manager
    if (empty($managers) && $branch_id > 0) {
        // If the employee is a Manager themselves, they don't have a department manager above them.
        if ($rank_category_id === 3 || stripos($job_title, 'Manager') !== false) {
            return [];
        }

        // Get all active managers in the same branch/department
        $mgr_stmt = $conn->prepare("
            SELECT m.employee_id as supervisor_employee_id, m.reports_to,
                   m.first_name, m.last_name, m.job_title,
                   u.user_id, u.full_name, u.email
            FROM employees m
            LEFT JOIN users u ON m.employee_id = u.employee_id AND u.is_active = 1
            WHERE m.branch_id = ? 
              AND m.is_active = 1 
              AND m.deleted_at IS NULL
              AND m.employee_id != ?
              AND (? = 0 OR m.department_id = ?)
              AND (m.rank_category_id = 3 OR m.job_title LIKE '%Manager%')
        ");
        $mgr_stmt->bind_param("iiii", $branch_id, $employee_id, $department_id, $department_id);
        $mgr_stmt->execute();
        $res = $mgr_stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['user_id'])) {
                $managers[$row['user_id']] = $row;
            }
        }
        $mgr_stmt->close();
    }

    return array_values($managers);
}

/**
 * Check if user is department manager of specific employee (supervisor's supervisor)
 */
function isDeptManagerOfEmployee($conn, $manager_user_id, $employee_id)
{
    $manager_user_id = (int)$manager_user_id;
    $employee_id = (int)$employee_id;

    // Get manager's employee_id
    $stmt = $conn->prepare("SELECT employee_id FROM users WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $manager_user_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $manager_employee_id = (int)($res['employee_id'] ?? 0);
    $stmt->close();

    if (!$manager_employee_id) {
        return false;
    }

    // 1. Try direct reports_to check first
    $stmt = $conn->prepare("
        SELECT COUNT(*) as count 
        FROM employees e
        JOIN employees s ON e.reports_to = s.employee_id
        WHERE e.employee_id = ? AND s.reports_to = ? AND e.is_active = 1 AND s.is_active = 1
    ");
    $stmt->bind_param("ii", $employee_id, $manager_employee_id);
    $stmt->execute();
    $count = (int)($stmt->get_result()->fetch_assoc()['count'] ?? 0);
    $stmt->close();

    if ($count > 0) {
        return true;
    }

    // 2. Fallback: Resolve employee's department managers using new logic
    $dept_managers = getDeptManagersOfEmployee($conn, $employee_id);
    foreach ($dept_managers as $mgr) {
        if ((int)$mgr['supervisor_employee_id'] === $manager_employee_id) {
            return true;
        }
    }

    return false;
}

/**
 * Notify all Branch Supervisors of an employee when department manager returns/rejects the evaluation
 */
function notifySupervisorOfReturnedEvaluation($conn, $employee_id, $evaluation_id, $manager_name)
{
    $employee_id = (int)$employee_id;
    $evaluation_id = (int)$evaluation_id;

    // Get employee details
    $emp_stmt = $conn->prepare("SELECT reports_to, branch_id, department_id FROM employees WHERE employee_id = ? LIMIT 1");
    $emp_stmt->bind_param("i", $employee_id);
    $emp_stmt->execute();
    $emp_info = $emp_stmt->get_result()->fetch_assoc();
    $emp_stmt->close();

    if (!$emp_info) {
        return false;
    }

    $reports_to = $emp_info['reports_to'] ? (int)$emp_info['reports_to'] : 0;
    $branch_id = $emp_info['branch_id'] ? (int)$emp_info['branch_id'] : 0;
    $department_id = $emp_info['department_id'] ? (int)$emp_info['department_id'] : 0;

    // Find all supervisors/managers who can confirm the rating (excluding the returning manager)
    $query = "
        SELECT DISTINCT u.user_id
        FROM users u
        JOIN employees s ON u.employee_id = s.employee_id
        WHERE s.is_active = 1 
          AND s.deleted_at IS NULL
          AND (
            (s.employee_id = ? AND ? > 0)
            OR (
              s.branch_id = ? 
              AND s.department_id = ? 
              AND s.employee_id != ?
              AND (s.rank_category_id = 4 OR s.job_title LIKE '%Supervisor%')
            )
          )
    ";

    $stmt = $conn->prepare($query);
    $stmt->bind_param("iiiii", $reports_to, $reports_to, $branch_id, $department_id, $employee_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $notified = false;
    $employee_name = getEmployeeNameById($conn, $employee_id);

    while ($row = $result->fetch_assoc()) {
        $supervisor_user_id = (int)$row['user_id'];
        
        $role_stmt = $conn->prepare("SELECT role FROM users WHERE user_id = ? LIMIT 1");
        $role_stmt->bind_param("i", $supervisor_user_id);
        $role_stmt->execute();
        $user_role_row = $role_stmt->get_result()->fetch_assoc();
        $role_stmt->close();
        $user_role = $user_role_row['role'] ?? 'Employee';

        if ($user_role === 'HR Supervisor') {
            $title = 'Evaluation Returned by Department Manager';
            $msg = $manager_name . ' returned the evaluation for ' . $employee_name . ' to your level for re-evaluation.';
            $link = BASE_URL . '/supervisor/pending-endorsements.php';
        } elseif ($user_role === 'HR Manager') {
            $title = 'Evaluation Returned by Department Manager';
            $msg = $manager_name . ' returned the evaluation for ' . $employee_name . ' to your level for re-evaluation.';
            $link = BASE_URL . '/manager/pending-approvals.php';
        } else {
            $title = 'Evaluation Returned by Department Manager';
            $msg = $manager_name . ' returned the evaluation for ' . $employee_name . ' to your level for re-evaluation.';
            $link = BASE_URL . '/employee/team-evaluation-packages.php';
        }

        createNotification(
            $conn,
            $supervisor_user_id,
            $title,
            $msg,
            $link
        );
        $notified = true;
    }
    $stmt->close();

    // Fallback: Notify HR Supervisor if no branch supervisors found
    if (!$notified) {
        $hr_supervisors_stmt = $conn->prepare("SELECT user_id FROM users WHERE role = 'HR Supervisor' AND branch_id = ? AND is_active = 1");
        $hr_supervisors_stmt->bind_param("i", $branch_id);
        $hr_supervisors_stmt->execute();
        $hr_supervisors = $hr_supervisors_stmt->get_result();
        $hr_notified = false;
        while ($hr_sup = $hr_supervisors->fetch_assoc()) {
            createNotification(
                $conn,
                (int)$hr_sup['user_id'],
                'Evaluation Returned by Department Manager',
                $manager_name . ' returned the evaluation for ' . $employee_name . ' for re-evaluation. (No supervisor assigned)',
                BASE_URL . '/supervisor/pending-endorsements.php'
            );
            $hr_notified = true;
            $notified = true;
        }
        $hr_supervisors_stmt->close();

        if (!$hr_notified) {
            $hr_all_stmt = $conn->prepare("SELECT user_id FROM users WHERE role = 'HR Supervisor' AND is_active = 1");
            $hr_all_stmt->execute();
            $hr_all_res = $hr_all_stmt->get_result();
            while ($hr_sup = $hr_all_res->fetch_assoc()) {
                createNotification(
                    $conn,
                    (int)$hr_sup['user_id'],
                    'Evaluation Returned by Department Manager',
                    $manager_name . ' returned the evaluation for ' . $employee_name . ' for re-evaluation. (No supervisor assigned)',
                    BASE_URL . '/supervisor/pending-endorsements.php'
                );
                $notified = true;
            }
            $hr_all_stmt->close();
        }
    }

    return $notified;
}

/**
 * Check if employee is a department manager (has subordinate supervisors who themselves have subordinates)
 */
function isDeptManagerRole($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if (!$employee_id) {
        return false;
    }

    if (getEmployeeHRRole($conn, $employee_id) !== null || isMainOfficeHumanResourcesEmployee($conn, $employee_id)) {
        return false;
    }

    // 1. Direct reports_to check: Check if there is any active employee whose supervisor reports to this employee
    $stmt = $conn->prepare("
        SELECT COUNT(*) as count
        FROM employees e
        JOIN employees s ON e.reports_to = s.employee_id
        WHERE s.reports_to = ? AND e.is_active = 1 AND s.is_active = 1
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $count = (int)($stmt->get_result()->fetch_assoc()['count'] ?? 0);
    $stmt->close();

    if ($count > 0) {
        return true;
    }

    // 2. Fallback check: is the employee themselves a Manager (rank_category_id = 3 or job_title containing Manager)?
    $stmt = $conn->prepare("
        SELECT rank_category_id, job_title 
        FROM employees 
        WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL 
        LIMIT 1
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $emp = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($emp) {
        $rank_category_id = (int)($emp['rank_category_id'] ?? 0);
        $job_title = $emp['job_title'] ?? '';
        if ($rank_category_id === 3 || stripos($job_title, 'Manager') !== false) {
            return true;
        }
    }

    return false;
}

/**
 * Get employee's HR role from active user accounts
 */
function getEmployeeHRRole($conn, $employee_id)
{
    $employee_id = (int)$employee_id;
    if (!$employee_id || !$conn) {
        return null;
    }
    $stmt = $conn->prepare("SELECT role FROM users WHERE employee_id = ? AND role IN ('HR Staff', 'HR Supervisor', 'HR Manager') AND is_active = 1 LIMIT 1");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $res ? $res['role'] : null;
}

function ensureEmployeeEvaluationStatusViewSchema($conn): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS employee_evaluation_status_views (
                employee_id INT NOT NULL PRIMARY KEY,
                last_viewed_at DATETIME NOT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (mysqli_sql_exception $e) {
        return false;
    }

    $ensured = true;
    return true;
}

function markEmployeeEvaluationStatusViewed($conn, $employee_id): bool
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0 || !ensureEmployeeEvaluationStatusViewSchema($conn)) {
        return false;
    }

    $stmt = $conn->prepare("
        INSERT INTO employee_evaluation_status_views (employee_id, last_viewed_at)
        VALUES (?, NOW())
        ON DUPLICATE KEY UPDATE last_viewed_at = NOW()
    ");
    $stmt->bind_param("i", $employee_id);
    $result = $stmt->execute();
    $stmt->close();

    return $result;
}

function isSupervisorLevelEmployee($employee): bool
{
    if (!is_array($employee)) {
        return false;
    }

    $rank_category_id = (int)($employee['rank_category_id'] ?? 0);
    $job_title = (string)($employee['job_title'] ?? '');

    return $rank_category_id === 4 || stripos($job_title, 'Supervisor') !== false;
}

function isMainOfficeHumanResourcesEmployee($conn, $employee_id): bool
{
    $employee_id = (int)$employee_id;
    if ($employee_id <= 0) {
        return false;
    }

    $stmt = $conn->prepare("
        SELECT d.department_name, b.branch_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.department_id
        LEFT JOIN branches b ON e.branch_id = b.branch_id
        WHERE e.employee_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return false;
    }

    $department = strtolower(trim((string)($row['department_name'] ?? '')));
    $branch = strtolower(trim((string)($row['branch_name'] ?? '')));

    $is_hr_department = in_array($department, ['human resources', 'human resource', 'hr'], true)
        || strpos($department, 'human resources') !== false;
    $is_main_office = strpos($branch, 'main') !== false || strpos($branch, 'head office') !== false;

    return $is_hr_department && $is_main_office;
}

/**
 * Calculate the original self-rating total score from the employee's initial submissions
 */
function getOriginalSelfRatingScore($conn, $evaluation_id)
{
    $evaluation_id = (int)$evaluation_id;
    if ($evaluation_id <= 0) {
        return null;
    }

    // Fetch the evaluation details (template weight splits)
    $eval_q = $conn->query("SELECT ev.*, et.kra_weight, et.behavior_weight 
                            FROM evaluations ev 
                            LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id 
                            WHERE ev.evaluation_id = $evaluation_id");
    
    if (!$eval_q || $eval_q->num_rows === 0) {
        return null;
    }
    
    $eval = $eval_q->fetch_assoc();
    $kra_weight_pct = (float)($eval['kra_weight'] ?? 80);
    $beh_weight_pct = (float)($eval['behavior_weight'] ?? 20);

    // Fetch original scores (score_value)
    $scores_q = $conn->query("SELECT es.score_value, ec.section, ec.weight 
                              FROM evaluation_scores es 
                              JOIN evaluation_criteria ec ON es.criterion_id = ec.criterion_id 
                              WHERE es.evaluation_id = $evaluation_id");
    if (!$scores_q) {
        return null;
    }

    $kra_subtotal = 0;
    $beh_total = 0;
    $beh_count = 0;

    while ($row = $scores_q->fetch_assoc()) {
        $score = (float)$row['score_value'];
        if ($row['section'] === 'KRA') {
            $weight = (float)$row['weight'];
            $weighted = round(($weight / 100) * $score, 2);
            $kra_subtotal += ($weight / 100) * $score;
        } else {
            $beh_total += $score;
            $beh_count++;
        }
    }

    $kra_subtotal = round($kra_subtotal, 2);
    $behavior_average = $beh_count > 0 ? round($beh_total / $beh_count, 2) : 0;
    return calculateEvalTotal($kra_subtotal, $behavior_average, $kra_weight_pct, $beh_weight_pct);
}

// ============================================
// Employee Portal — Career Movement Helpers
// ============================================

/**
 * Return the movement types a user is allowed to submit through the Employee Portal.
 *
 * Only Branch Supervisors (rank_category_id === 4) who have at least one subordinate
 * in their branch may submit Transfer requests.
 *
 * @param  int  $rank_category_id   The submitting employee's rank category (4 = Branch Supervisor).
 * @param  bool $has_subordinates   Whether the employee has at least one active branch employee.
 * @return array                    ['Transfer'] when eligible; [] otherwise.
 *
 * Requirements: 1.1, 1.2
 */
function buildAllowedMovementTypes(int $rank_category_id, bool $has_subordinates): array
{
    if ($rank_category_id === 4 && $has_subordinates === true) {
        return ['Transfer'];
    }
    return [];
}

/**
 * Get all active employees in a branch (and optionally department) for the Transfer request dropdown,
 * excluding the submitting supervisor themselves.
 *
 * @param mysqli $conn
 * @param int    $sup_employee_id  The supervisor's employee_id (excluded from results)
 * @param int    $branch_id        The branch to query
 * @param int    $department_id    Optional — when > 0, further restricts to same department
 * @return array  Rows with keys: employee_id, first_name, last_name, job_title
 */
function getBranchEmployeesForDropdown($conn, $sup_employee_id, $branch_id, int $department_id = 0): array
{
    $sup_employee_id = (int) $sup_employee_id;
    $branch_id       = (int) $branch_id;

    if ($branch_id <= 0) {
        return [];
    }

    if ($department_id > 0) {
        $stmt = $conn->prepare(
            "SELECT e.employee_id, e.employee_code, e.first_name, e.last_name, e.job_title, e.branch_id, e.department_id,
                    b.branch_name, d.department_name, rc.rank_name, rc.level_order
             FROM employees e
             LEFT JOIN branches b ON e.branch_id = b.branch_id
             LEFT JOIN departments d ON e.department_id = d.department_id
             LEFT JOIN rank_categories rc ON e.rank_category_id = rc.rank_category_id
             WHERE e.branch_id = ? AND e.department_id = ? AND e.is_active = 1 AND e.employee_id != ?
             ORDER BY e.last_name, e.first_name"
        );
        $stmt->bind_param("iii", $branch_id, $department_id, $sup_employee_id);
    } else {
        $stmt = $conn->prepare(
            "SELECT e.employee_id, e.employee_code, e.first_name, e.last_name, e.job_title, e.branch_id, e.department_id,
                    b.branch_name, d.department_name, rc.rank_name, rc.level_order
             FROM employees e
             LEFT JOIN branches b ON e.branch_id = b.branch_id
             LEFT JOIN departments d ON e.department_id = d.department_id
             LEFT JOIN rank_categories rc ON e.rank_category_id = rc.rank_category_id
             WHERE e.branch_id = ? AND e.is_active = 1 AND e.employee_id != ?
             ORDER BY e.last_name, e.first_name"
        );
        $stmt->bind_param("ii", $branch_id, $sup_employee_id);
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $employees = [];
    while ($row = $result->fetch_assoc()) {
        $employees[] = $row;
    }
    $stmt->close();

    return $employees;
}

/**
 * Return a human-readable label for a portal_workflow_stage ENUM value.
 *
 * Valid ENUM values and their labels:
 *   Pending_Branch_Manager  → "Pending Branch Manager"
 *   Pending_HR_Supervisor   → "Pending HR Supervisor"
 *   Pending_HR_Manager      → "Pending HR Manager"
 *   Approved                → "Approved"
 *   Rejected                → "Rejected"
 *
 * @param  string|null $stage  A portal_workflow_stage ENUM value.
 * @return string              Human-readable label, or '' for unknown/invalid values.
 *
 * Requirements: 8.2, 8.3
 */
function getPortalStageLabel($stage): string
{
    $labels = [
        'Pending_Branch_Manager' => 'Pending Branch Manager',
        'Pending_HR_Supervisor'  => 'Pending HR Supervisor',
        'Pending_HR_Manager'     => 'Pending HR Manager',
        'Approved'               => 'Approved',
        'Rejected'               => 'Rejected',
    ];

    return $labels[$stage] ?? '';
}

/**
 * Apply a stage transition for a Portal_Request approval workflow.
 *
 * Encodes the six valid transitions across the three-approver chain:
 *   Pending_Branch_Manager  + approve → Pending_HR_Supervisor
 *   Pending_Branch_Manager  + reject  → Rejected
 *   Pending_HR_Supervisor   + approve → Pending_HR_Manager
 *   Pending_HR_Supervisor   + reject  → Rejected
 *   Pending_HR_Manager      + approve → Approved
 *   Pending_HR_Manager      + reject  → Rejected
 *
 * Terminal states (Approved, Rejected) and any unrecognised stage/action combination
 * return null — callers must treat null as an authorization/logic error and abort.
 *
 * @param  string $current_stage  The current portal_workflow_stage value.
 * @param  string $action         The action being taken: 'approve' or 'reject'.
 * @return string|null            The next stage string, or null for invalid input.
 *
 * Requirements: 5.2, 5.3, 6.2, 6.3, 7.2, 7.3
 */
function applyStageTransition(string $current_stage, string $action): ?string
{
    $transitions = [
        'Pending_Branch_Manager' => [
            'approve' => 'Pending_HR_Supervisor',
            'reject'  => 'Rejected',
        ],
        'Pending_HR_Supervisor' => [
            'approve' => 'Pending_HR_Manager',
            'reject'  => 'Rejected',
        ],
        'Pending_HR_Manager' => [
            'approve' => 'Approved',
            'reject'  => 'Rejected',
        ],
    ];

    return $transitions[$current_stage][$action] ?? null;
}

/**
 * Validate a Transfer submission from the Employee Portal before inserting a career_movements record.
 *
 * Checks (in order):
 *  1. The target employee belongs to the submitter's branch (active, same branch_id).
 *  2. $new_branch_id is provided and is different from the employee's current branch.
 *  3. No duplicate pending Portal_Request already exists for the same employee.
 *
 * @param mysqli $conn
 * @param int    $submitter_branch_id  The branch_id of the submitting Branch Supervisor.
 * @param int    $submitter_emp_id     The employee_id of the submitting Branch Supervisor (unused
 *                                     in DB checks here but kept for future audit use).
 * @param int    $employee_id          The target employee being transferred.
 * @param mixed  $new_branch_id        The destination branch_id selected by the submitter.
 * @return string|null  Validation error message string, or null when input is valid.
 *
 * Requirements: 1.2, 1.3, 2.2, 4.1
 */
function validateTransferSubmission($conn, $submitter_branch_id, $submitter_emp_id, $employee_id, $new_branch_id): ?string
{
    $submitter_branch_id = (int) $submitter_branch_id;
    $submitter_emp_id    = (int) $submitter_emp_id;
    $employee_id         = (int) $employee_id;

    // --- Check 1: Employee must exist, be active, and belong to the submitter's branch ---
    if ($employee_id <= 0 || $submitter_branch_id <= 0) {
        return 'The selected employee is not eligible.';
    }

    $stmt = $conn->prepare(
        "SELECT branch_id FROM employees WHERE employee_id = ? AND branch_id = ? AND is_active = 1 LIMIT 1"
    );
    $stmt->bind_param("ii", $employee_id, $submitter_branch_id);
    $stmt->execute();
    $emp_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$emp_row) {
        return 'The selected employee is not eligible.';
    }

    $current_branch_id = (int) $emp_row['branch_id'];

    // --- Check 2: new_branch_id must be present and differ from the employee's current branch ---
    if (empty($new_branch_id) || (int) $new_branch_id <= 0) {
        return 'A different destination branch must be selected.';
    }

    if ((int) $new_branch_id === $current_branch_id) {
        return 'A different destination branch must be selected.';
    }

    // --- Check 3: No duplicate pending Portal_Request for this employee ---
    $stmt = $conn->prepare(
        "SELECT movement_id FROM career_movements
         WHERE employee_id = ? AND request_source = 'Employee Portal' AND approval_status = 'Pending'
         LIMIT 1"
    );
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $dup_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($dup_row) {
        return 'A pending Transfer request already exists for this employee.';
    }

    return null;
}

/**
 * Determine whether an actor is authorised to take an approval action on a Portal_Request.
 *
 * All three guards must pass for the function to return true:
 *   1. Stage match  — the movement's current portal_workflow_stage equals $required_stage.
 *   2. Branch match — when the required stage is 'Pending_Branch_Manager', the movement's
 *                     previous_branch_id must equal the actor's own branch_id.
 *   3. Self-approval — the actor must NOT be the user who originally logged the request
 *                      (logged_by field).
 *
 * @param  array  $movement        Associative array of the career_movements row (must include
 *                                 'portal_workflow_stage', 'previous_branch_id', 'logged_by').
 * @param  int    $actor_user_id   The user_id of the approver attempting the action.
 * @param  int    $actor_branch_id The branch_id of the approver (from their employee record).
 * @param  string $actor_role      The role string of the approver (not currently used in checks
 *                                 but kept for callers that pass it for logging/context).
 * @param  string $required_stage  The portal_workflow_stage the movement must be at for this
 *                                 action to be valid.
 * @return bool   true if all guards pass; false otherwise.
 *
 * Requirements: 5.4, 11.1, 11.2, 11.3, 11.4, 11.5
 */
function checkApprovalAuthorization(
    array  $movement,
    int    $actor_user_id,
    int    $actor_branch_id,
    string $actor_role,
    string $required_stage
): bool {
    // Guard 1: Stage must match the required stage
    if (($movement['portal_workflow_stage'] ?? null) !== $required_stage) {
        return false;
    }

    // Guard 2: Branch Manager actions are scoped to the movement's originating branch
    if ($required_stage === 'Pending_Branch_Manager') {
        if ((int)($movement['previous_branch_id'] ?? -1) !== $actor_branch_id) {
            return false;
        }
    }

    // Guard 3: Prevent self-approval — the actor must not be the original submitter
    if ($actor_user_id === (int)($movement['logged_by'] ?? 0)) {
        return false;
    }

    return true;
}

/**
 * Return HTML for either a single score circle or side-by-side original & adjusted circles
 */
function getEvaluationScoreCirclesHtml($conn, $evaluation_id, $current_score)
{
    $current_score = (float)$current_score;
    $original_score = getOriginalSelfRatingScore($conn, $evaluation_id);
    if ($original_score !== null && abs($current_score - $original_score) > 0.01) {
        return '
        <div class="d-flex align-items-center gap-2">
            <div class="score-circle score-circle-original" style="border-color:#94a3b8; min-width:82px; width:82px; height:82px;" data-bs-toggle="tooltip" data-bs-html="true" title="<strong>Original Self-Rating</strong><br>Score: ' . number_format($original_score, 2) . ' / 4.00">
                <div class="val text-secondary" style="font-size:1.2rem; color:#64748b !important;">' . number_format($original_score, 2) . '</div>
                <div class="lbl text-secondary" style="font-size:0.6rem; font-weight:700;">Original</div>
            </div>
            <div class="score-circle score-circle-adjusted" style="border-color:#16a34a; min-width:82px; width:82px; height:82px;" data-bs-toggle="tooltip" data-bs-html="true" title="<strong>Adjusted Final Rating</strong><br>Score: ' . number_format($current_score, 2) . ' / 4.00">
                <div class="val text-success total-score-val" style="font-size:1.2rem; color:#16a34a !important;">' . number_format($current_score, 2) . '</div>
                <div class="lbl text-success" style="font-size:0.6rem; font-weight:700;">Final / 4.00</div>
            </div>
        </div>';
    } else {
        return '
        <div class="score-circle" data-bs-toggle="tooltip" data-bs-html="true" title="<strong>Total Rating</strong><br>Score: ' . number_format($current_score, 2) . ' / 4.00">
            <div class="val total-score-val">' . number_format($current_score, 2) . '</div>
            <div class="lbl">/ 4.00</div>
        </div>';
    }
}
/**
 * Returns every active non-regular employee (OJT, Trainee, Probationary,
 * Project Based), regardless of when their contract or probation ends.
 * Each row includes a calculated `days_remaining` (negative = overdue) and `urgency`
 * (overdue | critical | warning | upcoming).
 */
function getExpiringNonRegularEmployees($conn, $daysThreshold = 60, $departmentId = 0)
{
    $nonRegularStatuses = "('OJT','Trainee','Probationary','Project Based','Project-Based')";
    $departmentId = (int) $departmentId;
    $departmentClause = $departmentId > 0 ? " AND e.department_id = {$departmentId}" : '';
    $result = $conn->query("
        SELECT e.employee_id, e.department_id, e.first_name, e.last_name, e.profile_picture,
               e.job_title, e.employment_status, e.hire_date,
               e.contract_start_date, e.contract_end_date,
               b.branch_name, d.department_name,
               CASE
                   WHEN e.contract_end_date IS NOT NULL
                       THEN DATEDIFF(e.contract_end_date, CURRENT_DATE())
                   WHEN e.employment_status = 'Probationary'
                       THEN DATEDIFF(DATE_ADD(e.hire_date, INTERVAL 6 MONTH), CURRENT_DATE())
                   WHEN e.employment_status IN ('OJT','Trainee')
                       THEN DATEDIFF(DATE_ADD(e.hire_date, INTERVAL 60 DAY), CURRENT_DATE())
                   ELSE NULL
               END AS days_remaining
        FROM employees e
        LEFT JOIN branches b ON e.branch_id = b.branch_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        WHERE e.is_active = 1
          AND e.employment_status IN {$nonRegularStatuses}
          AND e.employee_id NOT IN (
              SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL
          )
          {$departmentClause}
        ORDER BY
            CASE WHEN days_remaining IS NULL THEN 1 ELSE 0 END,
            days_remaining ASC,
            e.last_name ASC,
            e.first_name ASC
    ");

    $rows = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $d = $row['days_remaining'] !== null ? (int)$row['days_remaining'] : null;
            if ($d === null)    $row['urgency'] = 'unscheduled';
            elseif ($d < 0)     $row['urgency'] = 'overdue';
            elseif ($d <= 14)   $row['urgency'] = 'critical';
            elseif ($d <= 30)   $row['urgency'] = 'warning';
            else                $row['urgency'] = 'upcoming';
            $rows[] = $row;
        }
    }
    return $rows;
}
/**
 * Returns distinct color styling (bg, text color, border) for each employment status.
 */
function getEmploymentStatusBadgeStyle(string $status): array
{
    $statusMap = [
        'Regular'                        => ['bg' => '#d1fae5', 'color' => '#065f46', 'border' => '#a7f3d0'], // Emerald Green
        'Probationary'                   => ['bg' => '#e0e7ff', 'color' => '#3730a3', 'border' => '#c7d2fe'], // Royal Indigo
        'OJT'                            => ['bg' => '#f3e8ff', 'color' => '#6b21a8', 'border' => '#e9d5ff'], // Vibrant Purple
        'Trainee'                        => ['bg' => '#ccfbf1', 'color' => '#115e59', 'border' => '#99f6e4'], // Bright Teal
        'Project Based'                  => ['bg' => '#fef3c7', 'color' => '#92400e', 'border' => '#fde68a'], // Warm Amber
        'Project-Based'                  => ['bg' => '#fef3c7', 'color' => '#92400e', 'border' => '#fde68a'], // Warm Amber
        'Resignation'                    => ['bg' => '#ffedd5', 'color' => '#c2410c', 'border' => '#fed7aa'], // Warm Orange
        'Separated'                      => ['bg' => '#f3f4f6', 'color' => '#4b5563', 'border' => '#e5e7eb'], // Cool Slate
        'AWOL'                           => ['bg' => '#ffe4e6', 'color' => '#9f1239', 'border' => '#fecdd3'], // Crimson Red
        'Failed in Training'             => ['bg' => '#fee2e2', 'color' => '#991b1b', 'border' => '#fca5a5'], // Rose Red
        'Termination for Cause'          => ['bg' => '#7f1d1d', 'color' => '#ffffff', 'border' => '#991b1b'], // Dark Burgundy
        'Retirement'                     => ['bg' => '#e0f2fe', 'color' => '#075985', 'border' => '#bae6fd'], // Sky Blue
        'Death'                          => ['bg' => '#111827', 'color' => '#f9fafb', 'border' => '#374151'], // Dark Slate
        'Permanent or Total Disability'  => ['bg' => '#f5f3ff', 'color' => '#5b21b6', 'border' => '#ddd6fe'], // Deep Lavender
        'Others'                         => ['bg' => '#f3f4f6', 'color' => '#374151', 'border' => '#d1d5db'],
    ];

    return $statusMap[$status] ?? ['bg' => '#f3f4f6', 'color' => '#374151', 'border' => '#d1d5db'];
}

/**
 * Renders a distinct HTML badge for any employment status.
 */
function renderEmploymentStatusBadge(string $status, string $extraClass = ''): string
{
    $st = getEmploymentStatusBadgeStyle($status);
    $style = "background-color: {$st['bg']}; color: {$st['color']}; border: 1px solid {$st['border']}; font-weight: 600; font-size: 0.72rem; padding: 3px 9px; border-radius: 12px; display: inline-block; white-space: nowrap;";
    return sprintf('<span class="status-badge %s" style="%s">%s</span>', htmlspecialchars($extraClass), $style, htmlspecialchars($status));
}

/**
 * Ensures the employee_edit_history table exists in the database.
 */
function ensureEmployeeEditHistorySchema($conn): bool
{
    static $history_ensured = false;
    if ($history_ensured) return true;
    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS employee_edit_history (
                edit_id        INT AUTO_INCREMENT PRIMARY KEY,
                employee_id    INT NOT NULL,
                edited_by      INT NOT NULL,
                editor_name    VARCHAR(150) NOT NULL,
                editor_role    VARCHAR(50) NOT NULL,
                step_number    INT NULL,
                step_name      VARCHAR(100) NULL,
                change_summary TEXT NULL,
                changes_json   LONGTEXT NULL,
                ip_address     VARCHAR(45) NULL,
                created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_eeh_emp (employee_id),
                INDEX idx_eeh_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $history_ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureEmployeeEditHistorySchema error: ' . $e->getMessage());
        return false;
    }
}

function separateEmployeeAndDisableAccounts($conn, int $employeeId, string $status, string $date, ?string $remarks, int $actorId): void
{
    ensureAuditTrailSchema($conn);
    $conn->begin_transaction();
    try {
        $employee = annualQuery($conn, 'SELECT first_name,last_name,employee_code,is_active FROM employees
            WHERE employee_id=? AND deleted_at IS NULL FOR UPDATE', [$employeeId])[0] ?? null;
        if (!$employee) throw new DomainException('Employee not found.');

        $stmt = $conn->prepare('UPDATE employees SET is_active=0, employment_status=?, separation_date=?, separation_remarks=? WHERE employee_id=?');
        $stmt->bind_param('sssi', $status, $date, $remarks, $employeeId);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();

        $accounts = annualQuery($conn, "SELECT user_id,role FROM users WHERE employee_id=?
            AND role IN ('Employee','President and CEO','HR Manager','HR Supervisor','HR Staff')
            AND deleted_at IS NULL AND is_active=1 FOR UPDATE", [$employeeId]);
        $disabled = [];
        foreach ($accounts as $account) {
            annualQuery($conn, 'UPDATE users SET is_active=0 WHERE user_id=?', [(int)$account['user_id']]);
            $disabled[] = $account['role'] === 'Employee' ? 'Employee Portal' : $account['role'];
        }
        if ($changed || $disabled) {
            $name = trim($employee['first_name'].' '.$employee['last_name']);
            $access = $disabled ? 'Accounts disabled: '.implode(', ', $disabled).'.' : 'No active linked portal accounts required disabling.';
            $message = "$name ({$employee['employee_code']}): $status, effective $date. $access";
            logAudit($conn, $actorId, 'UPDATE', 'Employee', $employeeId, $message . ($remarks ? " Remarks: $remarks" : ''));
            $admins = annualQuery($conn, "SELECT user_id FROM users WHERE role='Admin'
                AND is_active=1 AND deleted_at IS NULL AND COALESCE(account_hold,0)=0");
            foreach ($admins as $admin) {
                createNotification($conn, $admin['user_id'], 'Employee separation processed', $message,
                    BASE_URL . '/admin/employee-accounts.php?search=' . rawurlencode($employee['employee_code'] ?: $name));
            }
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

/**
 * Ensures the separation_date and separation_remarks columns exist on the employees table.
 */
function ensureEmployeeSeparationColumns($conn): bool
{
    static $separation_ensured = false;
    if ($separation_ensured) return true;
    try {
        $chk = $conn->query("SHOW COLUMNS FROM employees LIKE 'separation_date'");
        if ($chk && $chk->num_rows === 0) {
            $conn->query("ALTER TABLE employees ADD COLUMN separation_date DATE NULL DEFAULT NULL AFTER contract_end_date");
        }
        $chk2 = $conn->query("SHOW COLUMNS FROM employees LIKE 'separation_remarks'");
        if ($chk2 && $chk2->num_rows === 0) {
            $conn->query("ALTER TABLE employees ADD COLUMN separation_remarks TEXT NULL DEFAULT NULL AFTER separation_date");
        }
        $status_column = $conn->query("SHOW COLUMNS FROM employees LIKE 'employment_status'")->fetch_assoc();
        $status_type = $status_column['Type'] ?? '';
        if (str_starts_with($status_type, 'enum(') && !str_contains($status_type, "'Others'")) {
            $extended_type = substr($status_type, 0, -1) . ",'Others')";
            $conn->query("ALTER TABLE employees MODIFY COLUMN employment_status $extended_type DEFAULT 'Regular'");
        }
        $separation_ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureEmployeeSeparationColumns error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Computes the differences between original and newly submitted employee data,
 * records the exact changes to employee_edit_history, and creates an audit log entry.
 */
function logEmployeeProfileEdit($conn, int $employee_id, int $editor_user_id, ?int $step_number, ?string $step_name, array $old_data, array $new_data, ?string $custom_summary = null): bool
{
    ensureEmployeeEditHistorySchema($conn);

    // Fetch editor user information
    $editor_name = 'System / HR Personnel';
    $editor_role = 'HR Personnel';
    $u_stmt = $conn->prepare("SELECT u.role, CONCAT(COALESCE(e.first_name,''), ' ', COALESCE(e.last_name,'')) as full_name, u.username FROM users u LEFT JOIN employees e ON u.employee_id = e.employee_id WHERE u.user_id = ?");
    if ($u_stmt) {
        $u_stmt->bind_param("i", $editor_user_id);
        $u_stmt->execute();
        $u_row = $u_stmt->get_result()->fetch_assoc();
        $u_stmt->close();
        if ($u_row) {
            $editor_role = $u_row['role'] ?: 'HR Personnel';
            $editor_name = trim($u_row['full_name']) ?: ($u_row['username'] ?: 'HR Personnel');
        }
    }

    // Comprehensive field label dictionary
    $field_labels = [
        'employee_code'        => 'Employee Code',
        'first_name'           => 'First Name',
        'last_name'            => 'Last Name',
        'middle_name'          => 'Middle Name',
        'name_extension'       => 'Name Extension',
        'date_of_birth'        => 'Date of Birth',
        'place_of_birth'       => 'Place of Birth',
        'gender'               => 'Gender',
        'civil_status'         => 'Civil Status',
        'height_m'             => 'Height (m)',
        'weight_kg'            => 'Weight (kg)',
        'blood_type'           => 'Blood Type',
        'citizenship'          => 'Citizenship',
        'sss_number'           => 'SSS No.',
        'philhealth_number'    => 'PhilHealth No.',
        'pagibig_number'       => 'Pag-IBIG No.',
        'tin_number'           => 'TIN No.',
        'telephone_number'     => 'Telephone No.',
        'mobile_number'        => 'Mobile No.',
        'personal_email'       => 'Personal Email',
        'hire_date'            => 'Engagement / Hire Date',
        'job_title'            => 'Job Title',
        'department_id'        => 'Department',
        'branch_id'            => 'Branch',
        'rank_category_id'     => 'Rank Category',
        'employment_status'    => 'Employment Status',
        'employment_type'      => 'Employment Type',
        'contract_start_date'  => 'Contract Start Date',
        'contract_end_date'    => 'Contract End Date',
        'separation_date'      => 'Separation Date',
        'separation_remarks'   => 'Separation Remarks',
        'profile_picture'      => 'Profile Picture',
        'res_street'           => 'Residential Street',
        'res_barangay'         => 'Residential Barangay',
        'res_city'             => 'Residential City',
        'res_province'         => 'Residential Province',
        'res_zip_code'         => 'Residential Zip Code',
        'perm_street'          => 'Permanent Street',
        'perm_barangay'        => 'Permanent Barangay',
        'perm_city'            => 'Permanent City',
        'perm_province'        => 'Permanent Province',
        'perm_zip_code'        => 'Permanent Zip Code',
        'spouse_first_name'    => 'Spouse First Name',
        'spouse_surname'       => 'Spouse Surname',
        'father_first_name'    => 'Father First Name',
        'father_surname'       => 'Father Surname',
        'mother_first_name'    => 'Mother First Name',
        'mother_maiden_surname'=> 'Mother Maiden Surname',
        'emergency_contact_name'         => 'Emergency Contact Name',
        'emergency_contact_relationship' => 'Emergency Contact Relationship',
        'emergency_contact_number'       => 'Emergency Contact Number',
        'is_related_to_company'          => 'Company Relationship Disclosure',
        'related_details'                => 'Company Relationship Details',
        'has_admin_offense'              => 'Admin Offense Disclosure',
        'admin_offense_details'          => 'Admin Offense Details',
        'has_criminal_charge'            => 'Criminal Charge Disclosure',
        'criminal_charge_details'        => 'Criminal Charge Details',
        'has_criminal_conviction'        => 'Criminal Conviction Disclosure',
        'criminal_conviction_details'    => 'Criminal Conviction Details',
        'has_been_separated'             => 'Previous Separation Disclosure',
        'separation_details'             => 'Previous Separation Details',
        'is_pwd'                         => 'PWD Status',
        'pwd_details'                    => 'PWD Details',
        'is_solo_parent'                 => 'Solo Parent Status',
        'solo_parent_details'            => 'Solo Parent Details',
        'has_recent_hospital'            => 'Recent Hospitalization Disclosure',
        'hospital_details'               => 'Hospitalization Details',
        'has_current_treatment'          => 'Current Medical Treatment',
        'treatment_details'              => 'Medical Treatment Details',
    ];

    // Branch & Department name resolver caches
    static $dept_map = null;
    static $branch_map = null;
    if ($dept_map === null) {
        $dept_map = [];
        $dres = $conn->query("SELECT department_id, department_name FROM departments");
        if ($dres) while ($dr = $dres->fetch_assoc()) $dept_map[(int)$dr['department_id']] = $dr['department_name'];
    }
    if ($branch_map === null) {
        $branch_map = [];
        $bres = $conn->query("SELECT branch_id, branch_name FROM branches");
        if ($bres) while ($br = $bres->fetch_assoc()) $branch_map[(int)$br['branch_id']] = $br['branch_name'];
    }

    $changes = [];
    $summary_parts = [];

    foreach ($field_labels as $f_key => $label) {
        if (!array_key_exists($f_key, $new_data)) continue;

        $old_val = isset($old_data[$f_key]) ? trim((string)$old_data[$f_key]) : '';
        $new_val = isset($new_data[$f_key]) ? trim((string)$new_data[$f_key]) : '';

        // Normalize numeric comparisons
        if (in_array($f_key, ['height_m', 'weight_kg'], true)) {
            if ($old_val !== '' && $new_val !== '' && abs((float)$old_val - (float)$new_val) < 0.0001) {
                continue;
            }
        } elseif (in_array($f_key, ['department_id', 'branch_id', 'rank_category_id'], true)) {
            if ((int)$old_val === (int)$new_val) {
                continue;
            }
        } elseif ($f_key === 'citizenship') {
            $norm_old = $old_val === '' ? 'Filipino' : $old_val;
            $norm_new = $new_val === '' ? 'Filipino' : $new_val;
            if (strcasecmp($norm_old, $norm_new) === 0) {
                continue;
            }
        }

        // Normalize nulls and booleans
        if ($old_val !== $new_val) {
            $display_old = $old_val;
            $display_new = $new_val;

            // Resolve branch & department names
            if ($f_key === 'department_id') {
                $display_old = $dept_map[(int)$old_val] ?? ($old_val ?: 'None');
                $display_new = $dept_map[(int)$new_val] ?? ($new_val ?: 'None');
            } elseif ($f_key === 'branch_id') {
                $display_old = $branch_map[(int)$old_val] ?? ($old_val ?: 'None');
                $display_new = $branch_map[(int)$new_val] ?? ($new_val ?: 'None');
            } elseif (in_array($f_key, ['is_related_to_company', 'has_admin_offense', 'has_criminal_charge', 'has_criminal_conviction', 'has_been_separated', 'is_pwd', 'is_solo_parent', 'has_recent_hospital', 'has_current_treatment'])) {
                $display_old = ((int)$old_val === 1) ? 'Yes' : 'No';
                $display_new = ((int)$new_val === 1) ? 'Yes' : 'No';
                if ($display_old === $display_new) continue;
            }

            $changes[$f_key] = [
                'label' => $label,
                'old'   => $display_old,
                'new'   => $display_new
            ];
            $summary_parts[] = $label;
        }
    }

    if (empty($changes) && empty($custom_summary)) {
        return false; // No changes to log
    }

    $summary = $custom_summary;
    if (empty($summary)) {
        if (!empty($summary_parts)) {
            $count = count($summary_parts);
            if ($count <= 3) {
                $summary = "Updated " . implode(', ', $summary_parts);
            } else {
                $summary = "Updated $count fields: " . implode(', ', array_slice($summary_parts, 0, 3)) . " and " . ($count - 3) . " more";
            }
        } else {
            $summary = "Updated profile details";
        }
    }

    $changes_json = !empty($changes) ? json_encode($changes, JSON_UNESCAPED_UNICODE) : null;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $stmt = $conn->prepare("INSERT INTO employee_edit_history (employee_id, edited_by, editor_name, editor_role, step_number, step_name, change_summary, changes_json, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param("iississss", $employee_id, $editor_user_id, $editor_name, $editor_role, $step_number, $step_name, $summary, $changes_json, $ip);
        $stmt->execute();
        $stmt->close();
    }

    // Also link with master logAudit with detailed previous/new values and branch/dept
    $emp_first = $new_data['first_name'] ?? ($old_data['first_name'] ?? '');
    $emp_last  = $new_data['last_name'] ?? ($old_data['last_name'] ?? '');
    
    $prev_lines = [];
    $new_lines = [];
    foreach ($changes as $ch) {
        $prev_lines[] = $ch['label'] . ': ' . ($ch['old'] !== '' ? $ch['old'] : '(none)');
        $new_lines[]  = $ch['label'] . ': ' . ($ch['new'] !== '' ? $ch['new'] : '(none)');
    }

    $audit_context = [
        'module'             => 'Employee Management',
        'target_employee_id' => $employee_id,
        'previous_value'     => !empty($prev_lines) ? implode(", ", $prev_lines) : null,
        'new_value'          => !empty($new_lines) ? implode(", ", $new_lines) : null,
        'branch_id'          => !empty($new_data['branch_id']) ? (int)$new_data['branch_id'] : (!empty($old_data['branch_id']) ? (int)$old_data['branch_id'] : null),
        'department_id'      => !empty($new_data['department_id']) ? (int)$new_data['department_id'] : (!empty($old_data['department_id']) ? (int)$old_data['department_id'] : null),
    ];

    logAudit($conn, $editor_user_id, 'UPDATE', 'Employee', $employee_id, "Profile edited by {$editor_role} ({$editor_name}) for employee {$emp_first} {$emp_last}. {$summary}", $audit_context);

    return true;
}

/**
 * Retrieves the profile edit history for a specific employee.
 */
function getEmployeeEditHistory($conn, int $employee_id, int $limit = 50): array
{
    ensureEmployeeEditHistorySchema($conn);
    $records = [];
    $stmt = $conn->prepare("SELECT * FROM employee_edit_history WHERE employee_id = ? ORDER BY created_at DESC LIMIT ?");
    if ($stmt) {
        $stmt->bind_param("ii", $employee_id, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['changes_json'])) {
                $row['changes_data'] = json_decode($row['changes_json'], true) ?: [];
            } else {
                $row['changes_data'] = [];
            }
            $records[] = $row;
        }
        $stmt->close();
    }

    // Separation and reactivation from the employee list were logged in the
    // master audit trail, including events recorded before this timeline update.
    $audit_stmt = $conn->prepare("SELECT a.log_id, a.user_id, a.details, a.timestamp,
            COALESCE(NULLIF(u.full_name, ''), NULLIF(u.username, ''), 'System / HR Personnel') AS editor_name,
            COALESCE(u.role, 'HR Personnel') AS editor_role
        FROM audit_logs a
        LEFT JOIN users u ON u.user_id = a.user_id
        WHERE a.entity_type = 'Employee' AND a.entity_id = ?
          AND a.action_type = 'UPDATE' AND a.action_status = 'Successful'
          AND (a.details LIKE 'Separated employee with status:%'
               OR a.details = 'Reactivated employee and reset separation record')
        ORDER BY a.timestamp DESC, a.log_id DESC LIMIT ?");
    if ($audit_stmt) {
        $audit_stmt->bind_param('ii', $employee_id, $limit);
        $audit_stmt->execute();
        $audit_rows = $audit_stmt->get_result();
        while ($audit = $audit_rows->fetch_assoc()) {
            $is_separation = str_starts_with((string)$audit['details'], 'Separated employee with status:');
            $records[] = [
                'edit_id' => -(int)$audit['log_id'],
                'employee_id' => $employee_id,
                'edited_by' => (int)($audit['user_id'] ?? 0),
                'editor_name' => $audit['editor_name'],
                'editor_role' => $audit['editor_role'],
                'step_name' => $is_separation ? 'Employee Separation' : 'Employee Reactivation',
                'change_summary' => $audit['details'],
                'changes_data' => [],
                'created_at' => $audit['timestamp'],
            ];
        }
        $audit_stmt->close();
    }

    usort($records, static function ($a, $b) {
        $by_date = strcmp((string)$b['created_at'], (string)$a['created_at']);
        return $by_date !== 0 ? $by_date : ((int)$b['edit_id'] <=> (int)$a['edit_id']);
    });
    return array_slice($records, 0, $limit);
}

/**
 * Normalizes and formats Philippine mobile numbers to standard 11-digit format starting with '0' (e.g., 09998988877).
 * Handles:
 *   - '09998988877' (standard format, preserves leading 0)
 *   - '9998988877'  (10 digits where Excel dropped the leading 0 -> prepends '0')
 *   - '+639998988877' or '639998988877' (international format -> '09998988877')
 *   - '0999-898-8877', '(0999) 898 8877', '0999.898.8877' (formats with spaces/dashes -> '09998988877')
 *
 * @param  string|int|null $number
 * @return string
 */
function formatPHMobileNumber($number): string
{
    if ($number === null || $number === '') {
        return '';
    }

    $str = trim((string)$number);
    if ($str === '') {
        return '';
    }

    // Strip non-digits
    $digits = preg_replace('/[^\d]/', '', $str);

    if ($digits === '') {
        return $str;
    }

    // 12 digits starting with 639 (e.g., 639998988877 from +639998988877) -> 09998988877
    if (strlen($digits) === 12 && str_starts_with($digits, '63') && substr($digits, 2, 1) === '9') {
        return '0' . substr($digits, 2);
    }

    // 10 digits starting with 9 (Excel dropped leading 0 e.g. 9998988877) -> 09998988877
    if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
        return '0' . $digits;
    }

    // 11 digits starting with 0 (standard e.g. 09998988877)
    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        return $digits;
    }

    // Otherwise return cleaned digits or string
    return $digits;
}

/**
 * Ensures evaluation_scores has a head_justification column for immediate-head KRA explanations.
 */
function ensureKraJustificationSchema(mysqli $conn): void
{
    static $ready = [];
    $key = spl_object_id($conn);
    if (isset($ready[$key])) {
        return;
    }
    $col = $conn->query("SHOW COLUMNS FROM evaluation_scores LIKE 'head_justification'");
    if ($col && $col->num_rows === 0) {
        $conn->query("ALTER TABLE evaluation_scores ADD COLUMN head_justification TEXT NULL AFTER manager_override_at");
    }
    $ready[$key] = true;
}

/**
 * Saves immediate-head justifications for altered evaluation items in a given section
 * ('KRA' or 'Behavior', up to 1,000 characters each), and clears justifications on
 * unaltered items whose rating matches the employee self-rating.
 */
function saveScoreSectionJustifications(mysqli $conn, int $evaluationId, string $section, array $justifications): void
{
    if ($evaluationId <= 0 || !in_array($section, ['KRA', 'Behavior'], true)) {
        return;
    }
    ensureKraJustificationSchema($conn);

    $clearStmt = $conn->prepare("
        UPDATE evaluation_scores es
        JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
        SET es.head_justification = NULL
        WHERE es.evaluation_id = ?
          AND ec.section = ?
          AND (es.supervisor_override_score IS NULL OR ABS(es.supervisor_override_score - es.score_value) < 0.005)
    ");
    if ($clearStmt) {
        $clearStmt->bind_param('is', $evaluationId, $section);
        $clearStmt->execute();
        $clearStmt->close();
    }

    if (empty($justifications)) {
        return;
    }

    $stmt = $conn->prepare("
        UPDATE evaluation_scores es
        JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
        SET es.head_justification = ?
        WHERE es.score_id = ?
          AND es.evaluation_id = ?
          AND ec.section = ?
          AND es.supervisor_override_score IS NOT NULL
          AND ABS(es.supervisor_override_score - es.score_value) >= 0.005
    ");
    if (!$stmt) {
        return;
    }
    $label = $section === 'Behavior' ? 'Core Behavior' : 'KRA';
    foreach ($justifications as $scoreId => $rawText) {
        $id = (int) $scoreId;
        if ($id <= 0 || !is_scalar($rawText)) {
            continue;
        }
        $text = trim((string) $rawText);
        if (mb_strlen($text) > 1000) {
            $stmt->close();
            throw new DomainException($label . ' justification must not exceed 1,000 characters per item.');
        }
        $val = $text === '' ? null : $text;
        $stmt->bind_param('siis', $val, $id, $evaluationId, $section);
        $stmt->execute();
    }
    $stmt->close();
}

function saveKraJustifications(mysqli $conn, int $evaluationId, array $justifications): void
{
    saveScoreSectionJustifications($conn, $evaluationId, 'KRA', $justifications);
}

function saveBehaviorJustifications(mysqli $conn, int $evaluationId, array $justifications): void
{
    saveScoreSectionJustifications($conn, $evaluationId, 'Behavior', $justifications);
}

/**
 * Render a 360 rater score with a hover/focus justification tooltip when applicable.
 */
function renderRaterScoreWithJustification(?float $scoreVal, ?float $selfScoreVal, string $justification, string $raterLabel = 'Rater Justification'): string
{
    if ($scoreVal === null) {
        return '—';
    }
    $scoreText = number_format($scoreVal, 2);
    $trimmedJustif = trim($justification);
    $scoreDiffers = $selfScoreVal !== null && abs($scoreVal - $selfScoreVal) >= 0.005;
    if ($trimmedJustif === '' && !$scoreDiffers) {
        return $scoreText;
    }

    $tooltipBody = $trimmedJustif !== ''
        ? nl2br(e($trimmedJustif), false)
        : '<em>No justification provided.</em>';
    $tooltipHtml = '<strong>' . e($raterLabel) . '</strong><br>' . $tooltipBody;
    $ariaText = $raterLabel . ': ' . ($trimmedJustif !== '' ? $trimmedJustif : 'No justification provided.');
    $stateClass = $trimmedJustif !== '' ? 'has-justification' : 'no-justification';
    $iconHtml = $trimmedJustif !== ''
        ? '<i class="fas fa-comment-dots consolidation-rater-justif-icon" aria-hidden="true"></i>'
        : '';

    return '<span class="consolidation-rater-score ' . $stateClass . '" tabindex="0" '
        . 'data-bs-toggle="tooltip" data-bs-placement="top" '
        . 'data-bs-custom-class="consolidation-justif-tooltip" data-bs-html="true" '
        . 'title="' . e($tooltipHtml) . '" aria-label="' . e($ariaText) . '">'
        . $scoreText . $iconHtml . '</span>';
}

/**
 * Return "<cycleId>_<employeeId>" => formatted pending rater position labels (e.g. ["HR Staff I (2)"]).
 */
function evaluationPendingRaterPositionsMap(mysqli $conn, string $kind, array $cycleIds): array
{
    if (!in_array($kind, ['annual', 'quarterly'], true)) {
        return [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $cycleIds), static fn($id) => $id > 0)));
    if (!$ids) {
        return [];
    }

    $in = implode(',', $ids);
    $cyclesRes = $conn->query("SELECT cycle_id, individual_evaluation_id FROM {$kind}_evaluation_cycles WHERE cycle_id IN ($in)");
    $individualIds = [];
    $departmentIds = [];
    if ($cyclesRes) {
        while ($c = $cyclesRes->fetch_assoc()) {
            if (!empty($c['individual_evaluation_id'])) {
                $individualIds[] = (int)$c['cycle_id'];
            } else {
                $departmentIds[] = (int)$c['cycle_id'];
            }
        }
        $cyclesRes->free();
    }

    $grouped = [];
    if ($individualIds) {
        $indIn = implode(',', $individualIds);
        $sql = "SELECT rr.cycle_id, rr.target_employee_id,
                    COALESCE(NULLIF(j.job_title,''), NULLIF(e.job_title,''), 'Unassigned position') AS position_name
                FROM {$kind}_required_raters rr
                JOIN employees e ON e.employee_id = rr.rater_employee_id
                LEFT JOIN job_titles j ON j.job_title_id = e.job_title_id
                WHERE rr.cycle_id IN ($indIn)
                  AND NOT EXISTS (
                      SELECT 1 FROM {$kind}_peer_submissions ps
                      WHERE ps.cycle_id = rr.cycle_id
                        AND ps.target_employee_id = rr.target_employee_id
                        AND ps.rater_employee_id = rr.rater_employee_id
                  )
                ORDER BY COALESCE(j.rank_category_id, 999), position_name";
        if ($res = $conn->query($sql)) {
            while ($row = $res->fetch_assoc()) {
                $key = (int)$row['cycle_id'] . '_' . (int)$row['target_employee_id'];
                $grouped[$key][] = (string)$row['position_name'];
            }
            $res->free();
        }
    }

    if ($departmentIds) {
        $deptIn = implode(',', $departmentIds);
        $eligSql = "(r.evaluation_id IS NOT NULL OR (e.is_active = 1 AND e.deleted_at IS NULL AND e.employment_status = 'Regular'))";
        $sql = "SELECT m.cycle_id, m.employee_id AS target_employee_id,
                    COALESCE(NULLIF(r.position_name,''), NULLIF(j.job_title,''), NULLIF(e.job_title,''), 'Unassigned position') AS position_name
                FROM {$kind}_evaluation_members m
                JOIN {$kind}_evaluation_members r ON r.cycle_id = m.cycle_id AND r.employee_id <> m.employee_id
                JOIN employees e ON e.employee_id = r.employee_id
                LEFT JOIN job_titles j ON j.job_title_id = COALESCE(NULLIF(r.position_id, 0), e.job_title_id)
                WHERE m.cycle_id IN ($deptIn)
                  AND {$eligSql}
                  AND NOT EXISTS (
                      SELECT 1 FROM {$kind}_peer_submissions ps
                      WHERE ps.cycle_id = m.cycle_id
                        AND ps.target_employee_id = m.employee_id
                        AND ps.rater_employee_id = r.employee_id
                  )
                ORDER BY COALESCE(j.rank_category_id, 999), position_name";
        if ($res = $conn->query($sql)) {
            while ($row = $res->fetch_assoc()) {
                $key = (int)$row['cycle_id'] . '_' . (int)$row['target_employee_id'];
                $grouped[$key][] = (string)$row['position_name'];
            }
            $res->free();
        }
    }

    $labelsByTarget = [];
    foreach ($grouped as $key => $positions) {
        $counts = array_count_values($positions);
        $labels = [];
        foreach ($counts as $pos => $cnt) {
            $labels[] = $cnt > 1 ? "{$pos} ({$cnt})" : $pos;
        }
        $labelsByTarget[$key] = $labels;
    }
    return $labelsByTarget;
}

/**
 * Format the Bootstrap tooltip HTML showing 360 participation counts and pending rater positions.
 */
function buildPeerParticipationTooltipHtml(int $receivedCount, int $expectedCount, array $pendingPositionLabels): string
{
    if ($expectedCount <= 0) {
        return e('No coworker ratings required; excludes self-rating.');
    }
    $summary = $receivedCount . ' of ' . $expectedCount . ' expected coworker ratings submitted; excludes self-rating.';
    if (!$pendingPositionLabels) {
        return e($summary) . '<br><strong>All required positions have rated.</strong>';
    }
    return e($summary) . '<br><strong>Not yet rated:</strong> ' . e(implode(', ', $pendingPositionLabels));
}

/**
 * Render the Developmental Plan table section for Annual / Quarterly evaluation views.
 */
function renderEvaluationDevPlanSection(array $plans, string $prefix = 'annual'): string
{
    $p = $prefix === 'quarterly' ? 'quarterly' : 'annual';
    $html = '<section class="mb-4"><h3 class="h5 ' . $p . '-review-section"><span><i class="fas fa-seedling me-2" aria-hidden="true"></i>Developmental Plan</span></h3>';
    if (!$plans) {
        $html .= '<p class="small text-muted">No developmental plan items added.</p>';
    } else {
        $html .= '<div class="table-responsive ' . $p . '-submitted-plan-wrap">'
            . '<table class="table table-bordered align-middle mb-0 ' . $p . '-submitted-plan-table">'
            . '<thead class="table-light"><tr><th>Area for Improvement / Development</th><th>Support Needed / Action Plan</th><th>Target Time Frame</th></tr></thead>'
            . '<tbody>';
        foreach ($plans as $plan) {
            $area = trim((string)($plan['improvement_area'] ?? ''));
            $support = trim((string)($plan['support_needed'] ?? ''));
            $time = trim((string)($plan['time_frame'] ?? ''));
            $html .= '<tr>'
                . '<td data-label="Area for Improvement / Development" class="fw-semibold text-dark">' . e($area !== '' ? $area : '—') . '</td>'
                . '<td data-label="Support Needed / Action Plan">' . e($support !== '' ? $support : '—') . '</td>'
                . '<td data-label="Target Time Frame"><span class="badge bg-light text-dark border">' . e($time !== '' ? $time : '—') . '</span></td>'
                . '</tr>';
        }
        $html .= '</tbody></table></div>';
    }
    $html .= '</section>';
    return $html;
}
?>
