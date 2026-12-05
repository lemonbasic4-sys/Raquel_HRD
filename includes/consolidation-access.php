<?php
function consolidationPositionGroup(string $title): string
{
    return preg_replace('/\s+(?:[IVXLCDM]+|[0-9]+)$/i', '', trim($title));
}

function consolidationGrant($conn, int $userId): ?array
{
    try {
        return annualQuery($conn, "SELECT e.employee_id,e.department_id,j.job_title
            FROM users u JOIN employees e ON e.employee_id=u.employee_id
            JOIN annual_consolidation_access a ON a.employee_id=e.employee_id
                AND a.department_id=e.department_id AND a.job_title_id=e.job_title_id
            JOIN job_titles j ON j.job_title_id=e.job_title_id
            WHERE u.user_id=? AND u.role IN ('Employee','HR Staff','HR Supervisor','HR Manager')
              AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
              AND e.is_active=1 AND e.deleted_at IS NULL",[$userId])[0] ?? null;
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() !== 1146) throw $error;
        return null;
    }
}
