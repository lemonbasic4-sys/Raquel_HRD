<?php
function deleteApprovedEmployee(mysqli $conn, int $eid): void
{
    if ($conn->query("SELECT evaluation_id FROM evaluations WHERE employee_id = $eid LIMIT 1")->num_rows) {
        throw new DomainException('Evaluation history prevents permanent deletion. You can archive this employee.');
    }
    $affected_shared_behavior_cohorts = getEmployeeSharedBehaviorPackageCohorts($conn, $eid);
    $conn->query("DELETE FROM users WHERE employee_id = $eid");
    // Delete the employee and all normalized sub-tables.
    $tables = [
        'employee_details',
        'employee_government_ids',
        'employee_addresses',
        'employee_contacts',
        'employee_emergency_contacts',
        'employee_disclosures',
        'employee_family',
        'employee_children',
        'employee_siblings',
        'employee_education',
        'employee_work_experience',
        'employee_trainings',
        'employee_voluntary_work',
        'employee_eligibility',
        'employee_skills',
        'employee_recognitions',
        'employee_memberships',
        'employee_real_properties',
        'employee_personal_properties',
        'employee_liabilities',
        'employee_references'
    ];
    foreach ($tables as $tbl) {
        $conn->query("DELETE FROM $tbl WHERE employee_id = $eid");
    }

    $conn->query("DELETE FROM employees WHERE employee_id = $eid");
    refreshSharedBehaviorAfterEmployeeDeletion($conn, $affected_shared_behavior_cohorts, (int)($_SESSION['user_id'] ?? 0));
    logAudit($conn, $_SESSION['user_id'], 'DELETE', 'Employee', $eid, 'Permanently deleted employee');
}
