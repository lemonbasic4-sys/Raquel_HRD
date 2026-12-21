<?php
function employeeArchiveDetails(mysqli $conn, int $eid): ?array
{
    $result = $conn->query("SELECT a.reason,a.archived_at,u.full_name FROM employee_archives a
        LEFT JOIN users u ON u.user_id=a.archived_by WHERE a.employee_id=$eid");
    return $result->fetch_assoc();
}

function employeeArchivePendingWork(mysqli $conn, int $eid, array $roles): array
{
    $queries = [
        "SELECT CONCAT(evaluation_type,' evaluation #',evaluation_id,' - ',status) FROM evaluations
         WHERE employee_id=$eid AND deleted_at IS NULL AND status IN ('Draft','Pending Self-Rating','Returned')",
        "SELECT CONCAT('Package #',rs.package_id,' - ',rs.step_label) FROM evaluation_package_route_steps rs
         JOIN evaluation_packages p ON p.package_id=rs.package_id
         WHERE rs.action_status IN ('Pending','Waiting') AND p.status NOT IN ('Approved and Applied','Cancelled')
         AND (rs.reviewer_employee_id=$eid OR rs.reviewer_user_id IN (SELECT user_id FROM users WHERE employee_id=$eid))"
    ];
    foreach (['HR Manager','HR Supervisor'] as $role) {
        if (!in_array($role,$roles,true)) continue;
        $queries[] = "SELECT CONCAT('Employee deletion approval - ',employee_name) FROM employee_deletion_requests
            WHERE status='Pending' AND reviewer_role='$role'";
        $statuses = $role === 'HR Manager' ? "'Pending Manager'" : "'Pending Supervisor','Pending HR Consolidation'";
        $queries[] = "SELECT CONCAT(ev.evaluation_type,' review #',ev.evaluation_id,' - ',ev.status) FROM evaluations ev
            JOIN employees e ON e.employee_id=ev.employee_id WHERE ev.status IN ($statuses) AND ev.deleted_at IS NULL AND e.is_active=1";
        $stage = $role === 'HR Manager' ? 'Pending_HR_Manager' : 'Pending_HR_Supervisor';
        $legacy = $role === 'HR Manager' ? " OR (approval_status='Pending' AND portal_workflow_stage IS NULL)" : '';
        $queries[] = "SELECT CONCAT('Career movement approval #',movement_id) FROM career_movements
            WHERE portal_workflow_stage='$stage' $legacy";
        if ($role === 'HR Manager') {
            $queries[] = "SELECT CONCAT('Regularization approval - ',e.first_name,' ',e.last_name)
                FROM regularization_requests r JOIN employees e ON e.employee_id=r.employee_id
                JOIN departments d ON d.department_id=e.department_id WHERE r.status='Pending' AND d.department_name='Human Resources'";
            $queries[] = "SELECT CONCAT('New employee approval - ',first_name,' ',last_name) FROM employee_add_requests WHERE status='Pending'";
            $queries[] = "SELECT CONCAT('Employee edit approval #',request_id) FROM employee_change_requests WHERE status='Pending'";
        }
    }
    $items = [];
    foreach ($queries as $query) {
        foreach ($conn->query($query)->fetch_all() as [$label]) $items[] = $label;
    }
    require_once __DIR__ . '/annual-evaluations.php';
    require_once __DIR__ . '/quarterly-evaluations.php';
    $linkedUser = $conn->query("SELECT user_id FROM users WHERE employee_id=$eid AND is_active=1
        AND deleted_at IS NULL AND account_hold=0 ORDER BY user_id LIMIT 1")->fetch_assoc();
    if ($linkedUser && ($actor = annualActor($conn,(int)$linkedUser['user_id']))) {
        $counts = ['Annual'=>annualPendingCount($conn,$actor), 'Quarterly'=>quarterlyPendingCount($conn,$actor)];
        foreach ($counts as $period=>$count) {
            if ($count > 0) $items[] = "$period evaluations - $count pending rating or review tasks";
        }
    }
    sort($items);
    return $items;
}
