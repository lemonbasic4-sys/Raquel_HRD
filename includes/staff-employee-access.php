<?php
/**
 * Shared helpers for System Admin HR Staff employee-management authorization
 * and HR Staff new-employee approval requests.
 */

/**
 * Ensures the staff_employee_access and employee_add_requests tables exist.
 */
function ensureStaffEmployeeAccessSchema($conn): void
{
    static $initialized = [];
    if (!$conn) {
        return;
    }
    $key = spl_object_id($conn);
    if (isset($initialized[$key])) {
        return;
    }

    $conn->query("CREATE TABLE IF NOT EXISTS staff_employee_access (
        user_id INT PRIMARY KEY,
        granted_by INT NULL,
        granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_sea_granted_at (granted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $conn->query("CREATE TABLE IF NOT EXISTS employee_add_requests (
        request_id INT AUTO_INCREMENT PRIMARY KEY,
        employee_code VARCHAR(50) NULL,
        first_name VARCHAR(100) NOT NULL,
        last_name VARCHAR(100) NOT NULL,
        job_title VARCHAR(150) NULL,
        department_id INT NULL,
        branch_id INT NULL,
        payload_json LONGTEXT NOT NULL,
        summary_text VARCHAR(500) NULL,
        submitted_by INT NOT NULL,
        status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
        reviewed_by INT NULL,
        reviewed_at DATETIME NULL,
        manager_notes TEXT NULL,
        created_employee_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_ear_status (status),
        INDEX idx_ear_submitted_by (submitted_by),
        INDEX idx_ear_name (first_name, last_name),
        INDEX idx_ear_code (employee_code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $initialized[$key] = true;
}

/**
 * Returns true only when the given active HR Staff user holds an Admin grant.
 */
function staffCanManageEmployees($conn, int $userId): bool
{
    if (!$conn || $userId <= 0) {
        return false;
    }
    ensureStaffEmployeeAccessSchema($conn);

    $stmt = $conn->prepare("
        SELECT 1
        FROM staff_employee_access a
        JOIN users u ON u.user_id = a.user_id
        LEFT JOIN employees e ON e.employee_id = u.employee_id
        WHERE a.user_id = ?
          AND u.role = 'HR Staff'
          AND u.is_active = 1
          AND u.deleted_at IS NULL
          AND COALESCE(u.account_hold, 0) = 0
          AND (u.employee_id IS NULL OR (e.is_active = 1 AND e.deleted_at IS NULL))
        LIMIT 1
    ");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $allowed = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();

    return $allowed;
}

/**
 * Counts pending HR Staff new-employee requests (all or for a specific submitter).
 */
function countPendingEmployeeAddRequests($conn, ?int $submittedBy = null): int
{
    if (!$conn) {
        return 0;
    }
    ensureStaffEmployeeAccessSchema($conn);

    if ($submittedBy !== null) {
        $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM employee_add_requests WHERE status = 'Pending' AND submitted_by = ?");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $submittedBy);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int) ($row['c'] ?? 0);
    }

    $res = $conn->query("SELECT COUNT(*) AS c FROM employee_add_requests WHERE status = 'Pending'");
    if (!$res) {
        return 0;
    }
    $row = $res->fetch_assoc();
    return (int) ($row['c'] ?? 0);
}

/**
 * Validates that no active/existing employee or pending add-request conflicts with name or employee code.
 *
 * @throws RuntimeException when a conflict is found.
 */
function assertNoDuplicateEmployeeOrPendingAdd($conn, string $firstName, string $lastName, ?string $employeeCode): void
{
    ensureStaffEmployeeAccessSchema($conn);

    $dupCheck = $conn->prepare("SELECT employee_id FROM employees WHERE first_name = ? AND last_name = ? LIMIT 1");
    $dupCheck->bind_param('ss', $firstName, $lastName);
    $dupCheck->execute();
    $hasEmpDup = (bool) $dupCheck->get_result()->fetch_row();
    $dupCheck->close();
    if ($hasEmpDup) {
        throw new RuntimeException("An employee named '$firstName $lastName' already exists in the system.");
    }

    if ($employeeCode !== null && $employeeCode !== '') {
        $codeCheck = $conn->prepare("SELECT employee_id FROM employees WHERE employee_code = ? LIMIT 1");
        $codeCheck->bind_param('s', $employeeCode);
        $codeCheck->execute();
        $hasCodeDup = (bool) $codeCheck->get_result()->fetch_row();
        $codeCheck->close();
        if ($hasCodeDup) {
            throw new RuntimeException("Employee ID '$employeeCode' already exists in the system.");
        }
    }

    $reqDup = $conn->prepare("SELECT request_id FROM employee_add_requests WHERE status = 'Pending' AND first_name = ? AND last_name = ? LIMIT 1");
    $reqDup->bind_param('ss', $firstName, $lastName);
    $reqDup->execute();
    $hasReqDup = (bool) $reqDup->get_result()->fetch_row();
    $reqDup->close();
    if ($hasReqDup) {
        throw new RuntimeException("A pending new-employee request for '$firstName $lastName' is already awaiting HR Manager approval.");
    }

    if ($employeeCode !== null && $employeeCode !== '') {
        $reqCode = $conn->prepare("SELECT request_id FROM employee_add_requests WHERE status = 'Pending' AND employee_code = ? LIMIT 1");
        $reqCode->bind_param('s', $employeeCode);
        $reqCode->execute();
        $hasReqCode = (bool) $reqCode->get_result()->fetch_row();
        $reqCode->close();
        if ($hasReqCode) {
            throw new RuntimeException("A pending new-employee request with Employee ID '$employeeCode' is already awaiting HR Manager approval.");
        }
    }
}

/**
 * Normalizes a 4-digit year string to YYYY-01-01 or null for date columns.
 */
function normalizePdsPeriodDate(?string $raw): ?string
{
    $val = trim((string) $raw);
    if ($val === '') {
        return null;
    }
    return strlen($val) === 4 ? ($val . '-01-01') : $val;
}

/**
 * Inserts a complete employee and normalized PDS child records from a structured payload.
 *
 * @return int Newly created employee_id.
 * @throws Throwable on validation or database error.
 */
function insertEmployeeRecordFromPayload($conn, array $payload, bool $manageTransaction = true): int
{
    $emp = $payload['employee'] ?? [];
    $details = $payload['details'] ?? [];
    $gov = $payload['government_ids'] ?? [];
    $contacts = $payload['contacts'] ?? [];
    $resAddr = $payload['addresses']['residential'] ?? [];
    $permAddr = $payload['addresses']['permanent'] ?? [];
    $disclosures = $payload['disclosures'] ?? [];
    $family = $payload['family'] ?? [];

    $first_name = trim((string) ($emp['first_name'] ?? ''));
    $last_name = trim((string) ($emp['last_name'] ?? ''));
    $employee_code = isset($emp['employee_code']) && $emp['employee_code'] !== '' ? (string) $emp['employee_code'] : null;

    if ($first_name === '' || $last_name === '') {
        throw new RuntimeException('Employee first and last name are required.');
    }

    if ($manageTransaction) {
        $conn->begin_transaction();
    }

    try {
        $dupCheck = $conn->prepare("SELECT employee_id FROM employees WHERE first_name = ? AND last_name = ? LIMIT 1");
        $dupCheck->bind_param('ss', $first_name, $last_name);
        $dupCheck->execute();
        $dupRow = $dupCheck->get_result()->fetch_row();
        $dupCheck->close();
        if ($dupRow) {
            throw new RuntimeException("An employee named '$first_name $last_name' already exists in the system.");
        }

        if ($employee_code !== null) {
            $codeCheck = $conn->prepare("SELECT employee_id FROM employees WHERE employee_code = ? LIMIT 1");
            $codeCheck->bind_param('s', $employee_code);
            $codeCheck->execute();
            $codeRow = $codeCheck->get_result()->fetch_row();
            $codeCheck->close();
            if ($codeRow) {
                throw new RuntimeException("Employee ID '$employee_code' already exists in the system.");
            }
        }

        $middle_name = (string) ($emp['middle_name'] ?? '');
        $name_extension = (string) ($emp['name_extension'] ?? '');
        $date_of_birth = !empty($emp['date_of_birth']) ? (string) $emp['date_of_birth'] : null;
        $place_of_birth = (string) ($emp['place_of_birth'] ?? '');
        $gender = !empty($emp['gender']) ? (string) $emp['gender'] : null;
        $civil_status = !empty($emp['civil_status']) ? (string) $emp['civil_status'] : null;
        $hire_date = !empty($emp['hire_date']) ? (string) $emp['hire_date'] : null;
        $job_title = (string) ($emp['job_title'] ?? '');
        $job_title_id = !empty($emp['job_title_id']) ? (int) $emp['job_title_id'] : null;
        $department_id = !empty($emp['department_id']) ? (int) $emp['department_id'] : null;
        $rank_category_id = !empty($emp['rank_category_id']) ? (int) $emp['rank_category_id'] : null;
        $branch_id = !empty($emp['branch_id']) ? (int) $emp['branch_id'] : null;
        $employment_status = (string) ($emp['employment_status'] ?? 'Regular');
        $employment_type = (string) ($emp['employment_type'] ?? 'Full-time');
        $contract_start_date = !empty($emp['contract_start_date']) ? (string) $emp['contract_start_date'] : null;
        $contract_end_date = !empty($emp['contract_end_date']) ? (string) $emp['contract_end_date'] : null;
        $profile_picture = !empty($emp['profile_picture']) ? (string) $emp['profile_picture'] : null;

        $stmt = $conn->prepare("INSERT INTO employees (
            employee_code, first_name, last_name, middle_name, name_extension,
            date_of_birth, place_of_birth, gender, civil_status,
            hire_date, job_title, job_title_id, department_id, rank_category_id, branch_id,
            employment_status, employment_type, contract_start_date, contract_end_date, profile_picture
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param(
            'sssssssssssiiiisssss',
            $employee_code, $first_name, $last_name, $middle_name, $name_extension,
            $date_of_birth, $place_of_birth, $gender, $civil_status,
            $hire_date, $job_title, $job_title_id, $department_id, $rank_category_id, $branch_id,
            $employment_status, $employment_type, $contract_start_date, $contract_end_date, $profile_picture
        );
        $stmt->execute();
        $new_id = (int) $stmt->insert_id;
        $stmt->close();

        // 1. Details
        $height_m = isset($details['height_m']) && $details['height_m'] !== null && $details['height_m'] !== '' ? (float) $details['height_m'] : null;
        $weight_kg = isset($details['weight_kg']) && $details['weight_kg'] !== null && $details['weight_kg'] !== '' ? (float) $details['weight_kg'] : null;
        $blood_type = !empty($details['blood_type']) ? (string) $details['blood_type'] : null;
        $citizenship = (string) ($details['citizenship'] ?? 'Filipino');
        $stmt = $conn->prepare("INSERT INTO employee_details (employee_id, height_m, weight_kg, blood_type, citizenship) VALUES (?,?,?,?,?)");
        $stmt->bind_param('iddss', $new_id, $height_m, $weight_kg, $blood_type, $citizenship);
        $stmt->execute();
        $stmt->close();

        // 2. Gov IDs
        $sss = (string) ($gov['sss_number'] ?? '');
        $philhealth = (string) ($gov['philhealth_number'] ?? '');
        $pagibig = (string) ($gov['pagibig_number'] ?? '');
        $tin = (string) ($gov['tin_number'] ?? '');
        $stmt = $conn->prepare("INSERT INTO employee_government_ids (employee_id, sss_number, philhealth_number, pagibig_number, tin_number) VALUES (?,?,?,?,?)");
        $stmt->bind_param('issss', $new_id, $sss, $philhealth, $pagibig, $tin);
        $stmt->execute();
        $stmt->close();

        // 3. Contacts
        $tel = (string) ($contacts['telephone_number'] ?? '');
        $mob = (string) ($contacts['mobile_number'] ?? '');
        $email = !empty($contacts['personal_email']) ? (string) $contacts['personal_email'] : null;
        $stmt = $conn->prepare("INSERT INTO employee_contacts (employee_id, telephone_number, mobile_number, personal_email) VALUES (?,?,?,?)");
        $stmt->bind_param('isss', $new_id, $tel, $mob, $email);
        $stmt->execute();
        $stmt->close();

        // 4 & 5. Addresses
        foreach (['Residential' => $resAddr, 'Permanent' => $permAddr] as $addrType => $addr) {
            if (!empty($addr['street']) || !empty($addr['city']) || !empty($addr['province'])) {
                $reg = (string) ($addr['region'] ?? '');
                $hno = (string) ($addr['house_no'] ?? '');
                $str = (string) ($addr['street'] ?? '');
                $sub = (string) ($addr['subdivision'] ?? '');
                $brg = (string) ($addr['barangay'] ?? '');
                $cty = (string) ($addr['city'] ?? '');
                $prv = (string) ($addr['province'] ?? '');
                $zip = (string) ($addr['zip_code'] ?? '');
                $stmt = $conn->prepare("INSERT INTO employee_addresses (employee_id, address_type, region, house_no, street, subdivision, barangay, city, province, zip_code) VALUES (?, ?, ?,?,?,?,?,?,?,?)");
                $stmt->bind_param('isssssssss', $new_id, $addrType, $reg, $hno, $str, $sub, $brg, $cty, $prv, $zip);
                $stmt->execute();
                $stmt->close();
            }
        }

        // 6. Emergency Contacts
        if (!empty($payload['emergency_contacts'])) {
            $stmt = $conn->prepare("INSERT INTO employee_emergency_contacts (employee_id, contact_name, relationship, contact_number, is_primary) VALUES (?,?,?,?,?)");
            foreach ($payload['emergency_contacts'] as $ec) {
                $ecName = trim((string) ($ec['contact_name'] ?? ''));
                if ($ecName === '') {
                    continue;
                }
                $ecRel = (string) ($ec['relationship'] ?? '');
                $ecNum = (string) ($ec['contact_number'] ?? '');
                $ecPri = (int) ($ec['is_primary'] ?? 0);
                $stmt->bind_param('isssi', $new_id, $ecName, $ecRel, $ecNum, $ecPri);
                $stmt->execute();
            }
            $stmt->close();
        }

        // 7. Disclosures
        $d_rel = (int) ($disclosures['is_related_to_company'] ?? 0);
        $d_rel_d = (string) ($disclosures['related_details'] ?? '');
        $d_adm = (int) ($disclosures['has_admin_offense'] ?? 0);
        $d_adm_d = (string) ($disclosures['admin_offense_details'] ?? '');
        $d_chg = (int) ($disclosures['has_criminal_charge'] ?? 0);
        $d_chg_d = (string) ($disclosures['criminal_charge_details'] ?? '');
        $d_cnv = (int) ($disclosures['has_criminal_conviction'] ?? 0);
        $d_cnv_d = (string) ($disclosures['criminal_conviction_details'] ?? '');
        $d_sep = (int) ($disclosures['has_been_separated'] ?? 0);
        $d_sep_d = (string) ($disclosures['separation_details'] ?? '');
        $d_pwd = (int) ($disclosures['is_pwd'] ?? 0);
        $d_pwd_d = (string) ($disclosures['pwd_details'] ?? '');
        $d_sol = (int) ($disclosures['is_solo_parent'] ?? 0);
        $d_sol_d = (string) ($disclosures['solo_parent_details'] ?? '');
        $d_hos = (int) ($disclosures['has_recent_hospital'] ?? 0);
        $d_hos_d = (string) ($disclosures['hospital_details'] ?? '');
        $d_trt = (int) ($disclosures['has_current_treatment'] ?? 0);
        $d_trt_d = (string) ($disclosures['treatment_details'] ?? '');
        $stmt = $conn->prepare("INSERT INTO employee_disclosures (
            employee_id, is_related_to_company, related_details, has_admin_offense, admin_offense_details,
            has_criminal_charge, criminal_charge_details, has_criminal_conviction, criminal_conviction_details,
            has_been_separated, separation_details, is_pwd, pwd_details, is_solo_parent, solo_parent_details,
            has_recent_hospital, hospital_details, has_current_treatment, treatment_details
        ) VALUES (?, ?,?,?,?, ?,?,?,?, ?,?,?,?, ?,?,?,?, ?,?)");
        $stmt->bind_param(
            'iisssssssssssssssss',
            $new_id, $d_rel, $d_rel_d, $d_adm, $d_adm_d, $d_chg, $d_chg_d,
            $d_cnv, $d_cnv_d, $d_sep, $d_sep_d, $d_pwd, $d_pwd_d,
            $d_sol, $d_sol_d, $d_hos, $d_hos_d, $d_trt, $d_trt_d
        );
        $stmt->execute();
        $stmt->close();

        // 8 & 9. Family (Spouse, Father, Mother)
        foreach (['Spouse' => $family['spouse'] ?? [], 'Father' => $family['father'] ?? []] as $mType => $fam) {
            $fSur = (string) ($fam['surname'] ?? '');
            $fFirst = (string) ($fam['first_name'] ?? '');
            if ($fSur !== '' || $fFirst !== '') {
                $fMid = (string) ($fam['middle_name'] ?? '');
                $fExt = (string) ($fam['name_extension'] ?? '');
                $fOcc = (string) ($fam['occupation'] ?? '');
                $stmt = $conn->prepare("INSERT INTO employee_family (employee_id, member_type, surname, first_name, middle_name, name_extension, occupation) VALUES (?, ?, ?,?,?,?,?)");
                $stmt->bind_param('issssss', $new_id, $mType, $fSur, $fFirst, $fMid, $fExt, $fOcc);
                $stmt->execute();
                $stmt->close();
            }
        }
        $mother = $family['mother'] ?? [];
        $mSur = (string) ($mother['surname'] ?? '');
        $mFirst = (string) ($mother['first_name'] ?? '');
        if ($mSur !== '' || $mFirst !== '') {
            $mMid = (string) ($mother['middle_name'] ?? '');
            $mOcc = (string) ($mother['occupation'] ?? '');
            $stmt = $conn->prepare("INSERT INTO employee_family (employee_id, member_type, surname, first_name, middle_name, occupation) VALUES (?, 'Mother', ?,?,?,?)");
            $stmt->bind_param('issss', $new_id, $mSur, $mFirst, $mMid, $mOcc);
            $stmt->execute();
            $stmt->close();
        }

        // 10. Children & Siblings
        if (!empty($payload['children'])) {
            $cstmt = $conn->prepare("INSERT INTO employee_children (employee_id, surname, first_name, middle_name, date_of_birth) VALUES (?,?,?,?,?)");
            foreach ($payload['children'] as $ch) {
                $cfn = trim((string) ($ch['first_name'] ?? ''));
                if ($cfn === '') {
                    continue;
                }
                $cs = (string) ($ch['surname'] ?? '');
                $cm = (string) ($ch['middle_name'] ?? '');
                $cd = !empty($ch['date_of_birth']) ? (string) $ch['date_of_birth'] : null;
                $cstmt->bind_param('issss', $new_id, $cs, $cfn, $cm, $cd);
                $cstmt->execute();
            }
            $cstmt->close();
        }

        if (!empty($payload['siblings'])) {
            $sstmt = $conn->prepare("INSERT INTO employee_siblings (employee_id, surname, first_name, middle_name, date_of_birth) VALUES (?,?,?,?,?)");
            foreach ($payload['siblings'] as $sb) {
                $sfn = trim((string) ($sb['first_name'] ?? ''));
                if ($sfn === '') {
                    continue;
                }
                $ss = (string) ($sb['surname'] ?? '');
                $sm = (string) ($sb['middle_name'] ?? '');
                $sd = !empty($sb['date_of_birth']) ? (string) $sb['date_of_birth'] : null;
                $sstmt->bind_param('issss', $new_id, $ss, $sfn, $sm, $sd);
                $sstmt->execute();
            }
            $sstmt->close();
        }

        // 11. Education
        if (!empty($payload['education'])) {
            $estmt = $conn->prepare("INSERT INTO employee_education (employee_id, education_level, school_name, degree_course, period_from, period_to, highest_level_units, year_graduated, honors_received) VALUES (?,?,?,?,?,?,?,?,?)");
            foreach ($payload['education'] as $ed) {
                $school = trim((string) ($ed['school_name'] ?? ''));
                if ($school === '') {
                    continue;
                }
                $lvl = (string) ($ed['education_level'] ?? '');
                $deg = (string) ($ed['degree_course'] ?? '');
                $pf = normalizePdsPeriodDate($ed['period_from'] ?? null);
                $pt = normalizePdsPeriodDate($ed['period_to'] ?? null);
                $un = (string) ($ed['highest_level_units'] ?? '');
                $yg = (string) ($ed['year_graduated'] ?? '');
                $hn = (string) ($ed['honors_received'] ?? '');
                $estmt->bind_param('issssssss', $new_id, $lvl, $school, $deg, $pf, $pt, $un, $yg, $hn);
                $estmt->execute();
            }
            $estmt->close();
        }

        // 12. Work Experience
        if (!empty($payload['work_experience'])) {
            $wstmt = $conn->prepare("INSERT INTO employee_work_experience (employee_id, date_from, date_to, job_title, company_name, monthly_salary, appointment_status, reason_for_leaving) VALUES (?,?,?,?,?,?,?,?)");
            foreach ($payload['work_experience'] as $wk) {
                $wt = trim((string) ($wk['job_title'] ?? ''));
                if ($wt === '') {
                    continue;
                }
                $wf = normalizePdsPeriodDate($wk['date_from'] ?? null);
                $wto = normalizePdsPeriodDate($wk['date_to'] ?? null);
                $wc = (string) ($wk['company_name'] ?? '');
                $ws = isset($wk['monthly_salary']) && $wk['monthly_salary'] !== null && $wk['monthly_salary'] !== '' ? (float) $wk['monthly_salary'] : null;
                $wa = (string) ($wk['appointment_status'] ?? '');
                $wr = (string) ($wk['reason_for_leaving'] ?? '');
                $wstmt->bind_param('issssdss', $new_id, $wf, $wto, $wt, $wc, $ws, $wa, $wr);
                $wstmt->execute();
            }
            $wstmt->close();
        }

        // 13. Trainings
        if (!empty($payload['trainings'])) {
            $tstmt = $conn->prepare("INSERT INTO employee_trainings (employee_id, date_from, date_to, training_title, training_type, no_of_hours, conducted_by) VALUES (?,?,?,?,?,?,?)");
            foreach ($payload['trainings'] as $tr) {
                $tt = trim((string) ($tr['training_title'] ?? ''));
                if ($tt === '') {
                    continue;
                }
                $tf = normalizePdsPeriodDate($tr['date_from'] ?? null);
                $tto = normalizePdsPeriodDate($tr['date_to'] ?? null);
                $ttype = (string) ($tr['training_type'] ?? '');
                $th = isset($tr['no_of_hours']) && $tr['no_of_hours'] !== null && $tr['no_of_hours'] !== '' ? (float) $tr['no_of_hours'] : null;
                $tc = (string) ($tr['conducted_by'] ?? '');
                $tstmt->bind_param('issssds', $new_id, $tf, $tto, $tt, $ttype, $th, $tc);
                $tstmt->execute();
            }
            $tstmt->close();
        }

        // 14. Voluntary Work
        if (!empty($payload['voluntary_work'])) {
            $vstmt = $conn->prepare("INSERT INTO employee_voluntary_work (employee_id, date_from, date_to, organization_name, organization_address, no_of_hours, position_nature) VALUES (?,?,?,?,?,?,?)");
            foreach ($payload['voluntary_work'] as $vw) {
                $vo = trim((string) ($vw['organization_name'] ?? ''));
                if ($vo === '') {
                    continue;
                }
                $vf = normalizePdsPeriodDate($vw['date_from'] ?? null);
                $vto = normalizePdsPeriodDate($vw['date_to'] ?? null);
                $va = (string) ($vw['organization_address'] ?? '');
                $vh = isset($vw['no_of_hours']) && $vw['no_of_hours'] !== null && $vw['no_of_hours'] !== '' ? (float) $vw['no_of_hours'] : null;
                $vp = (string) ($vw['position_nature'] ?? '');
                $vstmt->bind_param('issssds', $new_id, $vf, $vto, $vo, $va, $vh, $vp);
                $vstmt->execute();
            }
            $vstmt->close();
        }

        // 15. Eligibility
        if (!empty($payload['eligibility'])) {
            $elstmt = $conn->prepare("INSERT INTO employee_eligibility (employee_id, license_title, date_from, date_to, license_number, date_of_exam, place_of_exam) VALUES (?,?,?,?,?,?,?)");
            foreach ($payload['eligibility'] as $el) {
                $et = trim((string) ($el['license_title'] ?? ''));
                if ($et === '') {
                    continue;
                }
                $ef = normalizePdsPeriodDate($el['date_from'] ?? null);
                $eto = normalizePdsPeriodDate($el['date_to'] ?? null);
                $en = (string) ($el['license_number'] ?? '');
                $ed = !empty($el['date_of_exam']) ? (string) $el['date_of_exam'] : null;
                $ep = (string) ($el['place_of_exam'] ?? '');
                $elstmt->bind_param('issssss', $new_id, $et, $ef, $eto, $en, $ed, $ep);
                $elstmt->execute();
            }
            $elstmt->close();
        }

        // 16. Skills, Recognitions, Memberships
        if (!empty($payload['skills'])) {
            $skstmt = $conn->prepare("INSERT INTO employee_skills (employee_id, skill_name) VALUES (?,?)");
            foreach ($payload['skills'] as $sk) {
                $sk = trim((string) $sk);
                if ($sk === '') {
                    continue;
                }
                $skstmt->bind_param('is', $new_id, $sk);
                $skstmt->execute();
            }
            $skstmt->close();
        }

        if (!empty($payload['recognitions'])) {
            $rcstmt = $conn->prepare("INSERT INTO employee_recognitions (employee_id, recognition_title) VALUES (?,?)");
            foreach ($payload['recognitions'] as $rt) {
                $rt = trim((string) $rt);
                if ($rt === '') {
                    continue;
                }
                $rcstmt->bind_param('is', $new_id, $rt);
                $rcstmt->execute();
            }
            $rcstmt->close();
        }

        if (!empty($payload['memberships'])) {
            $mbstmt = $conn->prepare("INSERT INTO employee_memberships (employee_id, organization_name) VALUES (?,?)");
            foreach ($payload['memberships'] as $mb) {
                $mb = trim((string) $mb);
                if ($mb === '') {
                    continue;
                }
                $mbstmt->bind_param('is', $new_id, $mb);
                $mbstmt->execute();
            }
            $mbstmt->close();
        }

        // 17. Assets & Liabilities
        if (!empty($payload['real_properties'])) {
            $rpstmt = $conn->prepare("INSERT INTO employee_real_properties (employee_id, description, kind, exact_location, assessed_value, market_value, acquisition_year_mode, acquisition_cost) VALUES (?,?,?,?,?,?,?,?)");
            foreach ($payload['real_properties'] as $rp) {
                $rd = trim((string) ($rp['description'] ?? ''));
                if ($rd === '') {
                    continue;
                }
                $rk = (string) ($rp['kind'] ?? '');
                $rl = (string) ($rp['exact_location'] ?? '');
                $rav = isset($rp['assessed_value']) && $rp['assessed_value'] !== null && $rp['assessed_value'] !== '' ? (float) $rp['assessed_value'] : null;
                $rmv = isset($rp['market_value']) && $rp['market_value'] !== null && $rp['market_value'] !== '' ? (float) $rp['market_value'] : null;
                $ram = (string) ($rp['acquisition_year_mode'] ?? '');
                $rac = isset($rp['acquisition_cost']) && $rp['acquisition_cost'] !== null && $rp['acquisition_cost'] !== '' ? (float) $rp['acquisition_cost'] : null;
                $rpstmt->bind_param('isssddsd', $new_id, $rd, $rk, $rl, $rav, $rmv, $ram, $rac);
                $rpstmt->execute();
            }
            $rpstmt->close();
        }

        if (!empty($payload['personal_properties'])) {
            $ppstmt = $conn->prepare("INSERT INTO employee_personal_properties (employee_id, description, year_acquired, acquisition_cost) VALUES (?,?,?,?)");
            foreach ($payload['personal_properties'] as $pp) {
                $pd = trim((string) ($pp['description'] ?? ''));
                if ($pd === '') {
                    continue;
                }
                $py = (string) ($pp['year_acquired'] ?? '');
                $pc = isset($pp['acquisition_cost']) && $pp['acquisition_cost'] !== null && $pp['acquisition_cost'] !== '' ? (float) $pp['acquisition_cost'] : null;
                $ppstmt->bind_param('issd', $new_id, $pd, $py, $pc);
                $ppstmt->execute();
            }
            $ppstmt->close();
        }

        if (!empty($payload['liabilities'])) {
            $lstmt = $conn->prepare("INSERT INTO employee_liabilities (employee_id, nature_of_liability, creditor_name, outstanding_balance) VALUES (?,?,?,?)");
            foreach ($payload['liabilities'] as $lb) {
                $ln = trim((string) ($lb['nature_of_liability'] ?? ''));
                if ($ln === '') {
                    continue;
                }
                $lc = (string) ($lb['creditor_name'] ?? '');
                $bal = isset($lb['outstanding_balance']) && $lb['outstanding_balance'] !== null && $lb['outstanding_balance'] !== '' ? (float) $lb['outstanding_balance'] : null;
                $lstmt->bind_param('issd', $new_id, $ln, $lc, $bal);
                $lstmt->execute();
            }
            $lstmt->close();
        }

        // 18. References
        if (!empty($payload['references'])) {
            $rfstmt = $conn->prepare("INSERT INTO employee_references (employee_id, reference_name, reference_address, reference_telephone) VALUES (?,?,?,?)");
            foreach ($payload['references'] as $rf) {
                $rn = trim((string) ($rf['reference_name'] ?? ''));
                if ($rn === '') {
                    continue;
                }
                $ra = (string) ($rf['reference_address'] ?? '');
                $rt = (string) ($rf['reference_telephone'] ?? '');
                $rfstmt->bind_param('isss', $new_id, $rn, $ra, $rt);
                $rfstmt->execute();
            }
            $rfstmt->close();
        }

        if ($manageTransaction) {
            $conn->commit();
        }

        return $new_id;
    } catch (Throwable $e) {
        if ($manageTransaction) {
            $conn->rollback();
        }
        throw $e;
    }
}

/**
 * Queues an authorized HR Staff new-employee submission for HR Manager approval.
 *
 * @return int Created employee_add_requests.request_id.
 * @throws RuntimeException on duplicate or persistence error.
 */
function submitEmployeeAddRequest($conn, array $payload, int $submittedBy, string $summaryText = ''): int
{
    ensureStaffEmployeeAccessSchema($conn);

    $emp = $payload['employee'] ?? [];
    $firstName = trim((string) ($emp['first_name'] ?? ''));
    $lastName = trim((string) ($emp['last_name'] ?? ''));
    $employeeCode = isset($emp['employee_code']) && $emp['employee_code'] !== '' ? (string) $emp['employee_code'] : null;
    $jobTitle = (string) ($emp['job_title'] ?? '');
    $departmentId = !empty($emp['department_id']) ? (int) $emp['department_id'] : null;
    $branchId = !empty($emp['branch_id']) ? (int) $emp['branch_id'] : null;

    assertNoDuplicateEmployeeOrPendingAdd($conn, $firstName, $lastName, $employeeCode);

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Failed to encode employee submission data.');
    }

    if ($summaryText === '') {
        $summaryText = trim($jobTitle !== '' ? "$jobTitle ({$emp['employment_status']})" : 'New Employee PDS Submission');
    }

    $stmt = $conn->prepare("INSERT INTO employee_add_requests (
        employee_code, first_name, last_name, job_title, department_id, branch_id,
        payload_json, summary_text, submitted_by, status
    ) VALUES (?,?,?,?,?,?,?,?,?,'Pending')");
    $stmt->bind_param(
        'ssssiissi',
        $employeeCode,
        $firstName,
        $lastName,
        $jobTitle,
        $departmentId,
        $branchId,
        $json,
        $summaryText,
        $submittedBy
    );
    $stmt->execute();
    $requestId = (int) $stmt->insert_id;
    $stmt->close();

    return $requestId;
}

/**
 * Approves a pending employee_add_requests record, creates the live employee row atomically,
 * and returns details needed for follow-up notifications and audit logs.
 *
 * @return array{employee_id:int, full_name:string, submitted_by:int}
 * @throws Throwable on invalid request state or insertion failure.
 */
function approveEmployeeAddRequest($conn, int $requestId, int $reviewerId, string $managerNotes = ''): array
{
    ensureStaffEmployeeAccessSchema($conn);

    $conn->begin_transaction();
    try {
        $lock = $conn->prepare("SELECT * FROM employee_add_requests WHERE request_id = ? FOR UPDATE");
        $lock->bind_param('i', $requestId);
        $lock->execute();
        $row = $lock->get_result()->fetch_assoc();
        $lock->close();

        if (!$row || $row['status'] !== 'Pending') {
            throw new RuntimeException('New employee request not found or already processed.');
        }

        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        if (!is_array($payload) || empty($payload['employee'])) {
            throw new RuntimeException('Stored new-employee submission payload is invalid.');
        }

        $newEmployeeId = insertEmployeeRecordFromPayload($conn, $payload, false);

        $upd = $conn->prepare("UPDATE employee_add_requests
            SET status = 'Approved', reviewed_by = ?, reviewed_at = NOW(), manager_notes = ?, created_employee_id = ?
            WHERE request_id = ? AND status = 'Pending'");
        $upd->bind_param('isii', $reviewerId, $managerNotes, $newEmployeeId, $requestId);
        $upd->execute();
        $upd->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    if (function_exists('autoDetectAndLinkGovernanceApprover')) {
        autoDetectAndLinkGovernanceApprover($conn, $newEmployeeId);
    }

    return [
        'employee_id' => $newEmployeeId,
        'full_name' => trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? ''))),
        'submitted_by' => (int) ($row['submitted_by'] ?? 0),
    ];
}

/**
 * Sends a notification to all active HR Managers.
 */
function notifyActiveHrManagers($conn, string $title, string $message, string $link): void
{
    if (!$conn || !function_exists('createNotification')) {
        return;
    }
    $res = $conn->query("SELECT user_id FROM users WHERE role = 'HR Manager' AND is_active = 1 AND deleted_at IS NULL AND COALESCE(account_hold, 0) = 0");
    if (!$res) {
        return;
    }
    while ($mgr = $res->fetch_assoc()) {
        createNotification($conn, (int) $mgr['user_id'], $title, $message, $link);
    }
}
