<?php
function consolidationPositionGroup(string $title): string
{
    return preg_replace('/\s+(?:[IVXLCDM]+|[0-9]+)$/i', '', trim($title));
}

function consolidationGrant($conn, int $userId): ?array
{
    require_once __DIR__ . '/staff-employee-access.php';
    ensureStaffEmployeeAccessSchema($conn);
    return annualQuery($conn, "SELECT e.employee_id,e.department_id,COALESCE(j.job_title,'') AS job_title
        FROM staff_employee_access a JOIN users u ON u.user_id=a.user_id
        LEFT JOIN employees e ON e.employee_id=u.employee_id
        LEFT JOIN job_titles j ON j.job_title_id=e.job_title_id
        WHERE a.user_id=? AND u.role IN ('HR Staff','HR Supervisor','HR Manager')
          AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
          AND (u.employee_id IS NULL OR (e.is_active=1 AND e.deleted_at IS NULL))", [$userId])[0] ?? null;
}
