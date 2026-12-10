<?php
$page_title = 'Position Management';
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';

ensureAnnualVpSettings($conn);
$vpYear = (int)date('Y');
$currentParticipation = annualParticipantSql('e',(string)$vpYear);
$nextParticipation = annualParticipantSql('e',(string)($vpYear+1));
$vpRoster = array_column(annualQuery($conn,"SELECT e.employee_id,e.job_title_id,
    $currentParticipation AS current_setting,$nextParticipation AS next_setting
    FROM employees e JOIN job_titles j USING(job_title_id)
    WHERE j.job_title REGEXP '^(VP |Vice President )' AND e.is_active=1 AND e.deleted_at IS NULL
    ORDER BY j.job_title,e.last_name"),null,'employee_id');

function respondToPositionSave(string $message, string $type = 'success'): void
{
    $isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    if ($isAjax) {
        http_response_code($type === 'success' ? 200 : 422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['type' => $type, 'message' => $message]);
        exit;
    }

    $department = max(0, (int) ($_POST['return_department'] ?? $_GET['department'] ?? 0));
    $url = BASE_URL . '/manager/positions.php' . ($department > 0 ? '?department=' . $department : '');
    redirectWith($url, $type, $message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verifyCsrfToken();
    $action = $_POST['action'];

    if ($action === 'add_position' || $action === 'edit_position') {
        $position_name = trim($_POST['position_name'] ?? '');
        $department_id = !empty($_POST['department_id']) ? (int) $_POST['department_id'] : null;
        $rank_category_id = !empty($_POST['rank_category_id']) ? (int) $_POST['rank_category_id'] : null;
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        $is_head = isset($_POST['is_head']) ? 1 : 0;
        $reports_to = !empty($_POST['reports_to']) ? (int) $_POST['reports_to'] : null;

        if ($position_name === '') {
            respondToPositionSave('Position name is required.', 'danger');
        }

        $position_id = $action === 'edit_position' ? (int) ($_POST['position_id'] ?? 0) : 0;
        if ($position_id > 0 && positionReportsToWouldCreateCycle($conn, $position_id, (int) $reports_to)) {
            respondToPositionSave('This reporting line would create a circular organization structure.', 'danger');
        }

        $dupSql = "SELECT job_title_id FROM job_titles WHERE job_title = ? AND ";
        $dupSql .= $department_id === null ? "department_id IS NULL" : "department_id = ?";
        if ($action === 'edit_position') {
            $dupSql .= " AND job_title_id != ?";
        }
        $dupStmt = $conn->prepare($dupSql);
        if ($department_id === null && $action === 'edit_position') {
            $dupStmt->bind_param("si", $position_name, $position_id);
        } elseif ($department_id === null) {
            $dupStmt->bind_param("s", $position_name);
        } elseif ($action === 'edit_position') {
            $dupStmt->bind_param("sii", $position_name, $department_id, $position_id);
        } else {
            $dupStmt->bind_param("si", $position_name, $department_id);
        }
        $dupStmt->execute();
        if ($dupStmt->get_result()->num_rows > 0) {
            $dupStmt->close();
            respondToPositionSave('That position already exists for the selected department.', 'danger');
        }
        $dupStmt->close();

        if ($action === 'add_position') {
            if ($reports_to === null) {
                $stmt = $conn->prepare("INSERT INTO job_titles (job_title, department_id, rank_category_id, is_active, is_head, reports_to) VALUES (?, ?, ?, ?, ?, NULL)");
                $stmt->bind_param("siiii", $position_name, $department_id, $rank_category_id, $is_active, $is_head);
            } else {
                $stmt = $conn->prepare("INSERT INTO job_titles (job_title, department_id, rank_category_id, is_active, is_head, reports_to) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("siiiii", $position_name, $department_id, $rank_category_id, $is_active, $is_head, $reports_to);
            }
            $stmt->execute();
            $new_id = $stmt->insert_id;
            $stmt->close();
            logAudit($conn, $_SESSION['user_id'], 'CREATE', 'Position', $new_id, "Added position: $position_name");
            respondToPositionSave("Position \"$position_name\" added successfully.");
        }

        if ($position_id <= 0) {
            respondToPositionSave('Invalid position selected.', 'danger');
        }

        $vpUpdates = $_POST['vp_setting'] ?? [];
        foreach ($vpUpdates as $employeeId => $value) {
            if ((int)($vpRoster[$employeeId]['job_title_id'] ?? 0) !== $position_id
                || (int)($_POST['vp_year'] ?? 0) !== $vpYear+1 || !in_array($value,['0','1'],true)) {
                respondToPositionSave('The VP assignment or effective year changed. Refresh and try again.', 'danger');
            }
        }
        $conn->begin_transaction();
        if ($reports_to === null) {
            $stmt = $conn->prepare("UPDATE job_titles SET job_title = ?, department_id = ?, rank_category_id = ?, is_active = ?, is_head = ?, reports_to = NULL WHERE job_title_id = ?");
            $stmt->bind_param("siiiii", $position_name, $department_id, $rank_category_id, $is_active, $is_head, $position_id);
        } else {
            $stmt = $conn->prepare("UPDATE job_titles SET job_title = ?, department_id = ?, rank_category_id = ?, is_active = ?, is_head = ?, reports_to = ? WHERE job_title_id = ?");
            $stmt->bind_param("siiiiii", $position_name, $department_id, $rank_category_id, $is_active, $is_head, $reports_to, $position_id);
        }
        $stmt->execute();
        $stmt->close();
        foreach ($vpUpdates as $employeeId => $value) {
            if ((int)$value === (int)$vpRoster[$employeeId]['next_setting']) continue;
            annualQuery($conn,'INSERT INTO annual_vp_participation(employee_id,effective_year,participates,changed_by)
                VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE participates=VALUES(participates),changed_by=VALUES(changed_by)',
                [(int)$employeeId,$vpYear+1,(int)$value,(int)$_SESSION['user_id']]);
        }
        logAudit($conn, $_SESSION['user_id'], 'UPDATE', 'Position', $position_id, "Updated position: $position_name");
        $conn->commit();
        respondToPositionSave("Position \"$position_name\" updated successfully.");
    }
}

if (isset($_GET['delete_position']) && is_numeric($_GET['delete_position'])) {
    $position_id = (int) $_GET['delete_position'];
    $stmt = $conn->prepare("SELECT job_title FROM job_titles WHERE job_title_id = ?");
    $stmt->bind_param("i", $position_id);
    $stmt->execute();
    $position = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$position) {
        redirectWith(BASE_URL . '/manager/positions.php', 'danger', 'Position not found.');
    }

    $position_name = $position['job_title'];
    $check = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM employees
        WHERE job_title_id = ?
           OR (job_title = ? AND (job_title_id IS NULL OR job_title_id = 0))
    ");
    $check->bind_param("is", $position_id, $position_name);
    $check->execute();
    $assigned_count = (int) $check->get_result()->fetch_assoc()['cnt'];
    $check->close();

    if ($assigned_count > 0) {
        redirectWith(BASE_URL . '/manager/positions.php', 'danger', "Cannot delete \"$position_name\" because $assigned_count employee(s) are using it.");
    }

    $stmt = $conn->prepare("DELETE FROM job_titles WHERE job_title_id = ?");
    $stmt->bind_param("i", $position_id);
    $stmt->execute();
    $stmt->close();
    logAudit($conn, $_SESSION['user_id'], 'DELETE', 'Position', $position_id, "Deleted position: $position_name");
    redirectWith(BASE_URL . '/manager/positions.php', 'success', "Position \"$position_name\" deleted successfully.");
}

require_once '../includes/header.php';

$departments = $conn->query("SELECT department_id, department_name FROM departments ORDER BY department_name")->fetch_all(MYSQLI_ASSOC);
$rankCategories = $conn->query("SELECT rank_category_id, rank_name FROM rank_categories WHERE is_active = 1 ORDER BY level_order, rank_name")->fetch_all(MYSQLI_ASSOC);
$selected_department = isset($_GET['department']) && $_GET['department'] !== '' ? max(0, (int) $_GET['department']) : 0;
$positionWhere = $selected_department > 0 ? "WHERE jt.department_id = $selected_department" : "";
$employeePositionWhere = $selected_department > 0 ? "AND department_id = $selected_department" : "";

$positions = $conn->query("
    SELECT jt.*,
           d.department_name,
           rc.rank_name,
           parent.job_title AS reports_to_title,
           (
               SELECT COUNT(*)
               FROM employees e
               WHERE e.job_title_id = jt.job_title_id
                  OR (e.job_title = jt.job_title AND (e.job_title_id IS NULL OR e.job_title_id = 0))
           ) AS employee_count
    FROM job_titles jt
    LEFT JOIN departments d ON jt.department_id = d.department_id
    LEFT JOIN rank_categories rc ON jt.rank_category_id = rc.rank_category_id
    LEFT JOIN job_titles parent ON jt.reports_to = parent.job_title_id
    $positionWhere
    ORDER BY d.department_name,
             COALESCE(rc.level_order, 2147483647),
             jt.job_title
");
$positionOptions = $conn->query("
    SELECT parent.job_title_id, parent.job_title, parent.department_id, parent.reports_to, parent.is_active,
           d.department_name
    FROM job_titles parent
    LEFT JOIN departments d ON d.department_id = parent.department_id
    ORDER BY d.department_name, parent.job_title
")->fetch_all(MYSQLI_ASSOC);

$positionCount = $positions->num_rows;
$activePositionCount = (int) $conn->query("SELECT COUNT(*) AS cnt FROM job_titles " . ($selected_department > 0 ? "WHERE is_active = 1 AND department_id = $selected_department" : "WHERE is_active = 1"))->fetch_assoc()['cnt'];
$inactivePositionCount = max(0, $positionCount - $activePositionCount);
$employeesWithManagedPositions = (int) $conn->query("SELECT COUNT(*) AS cnt FROM employees WHERE job_title_id IS NOT NULL $employeePositionWhere")->fetch_assoc()['cnt'];
?>

<style>
    .btn-head {
        background: linear-gradient(135deg, #BD9414 0%, #E2B11B 100%);
        color: #fff;
        border: none;
        padding: 0.5rem 1.25rem;
        border-radius: 8px;
        font-weight: 500;
        transition: all 0.3s ease;
    }

    .btn-head:hover {
        background: linear-gradient(135deg, #A17F11 0%, #C49B17 100%);
        color: #fff;
        transform: translateY(-2px);
        box-shadow: 0 5px 15px rgba(189, 148, 20, 0.4);
    }

    .btn-staff {
        background: linear-gradient(135deg, #4e73df 0%, #224abe 100%);
        color: #fff;
        border: none;
        padding: 0.5rem 1.25rem;
        border-radius: 8px;
        font-weight: 500;
        transition: all 0.3s ease;
    }

    .btn-staff:hover {
        background: linear-gradient(135deg, #2e59d9 0%, #1e3bb3 100%);
        color: #fff;
        transform: translateY(-2px);
        box-shadow: 0 5px 15px rgba(78, 115, 223, 0.4);
    }

    .modal-header-head {
        background: linear-gradient(to right, #BD9414, #E2B11B) !important;
        color: #fff !important;
        border-bottom: none;
    }

    .modal-header-staff {
        background: linear-gradient(to right, #4e73df, #224abe) !important;
        color: #fff !important;
        border-bottom: none;
    }

    .student-list { display: flex; flex-direction: column; gap: 12px; }
    .student-item { background: #fff; border-radius: 12px; padding: 15px; display: flex; align-items: flex-start; gap: 12px; border: 1px solid #eee; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
    .student-name { font-weight: 700; color: var(--primary-blue); margin-bottom: 2px; }
    .student-meta { font-size: 0.85rem; color: #666; }
    .btn-xs { padding: 2px 8px; font-size: 0.75rem; }
    .position-toolbar { align-items: center; display: flex; flex-wrap: wrap; gap: 10px; }
    .position-toolbar .form-select { min-width: 210px; }
    .position-save-toast-stack {
        position: fixed;
        right: 1rem;
        bottom: 1rem;
        z-index: 20000;
        display: flex;
        flex-direction: column;
        gap: .65rem;
        pointer-events: none;
    }
    .position-save-toast {
        display: flex;
        align-items: center;
        gap: .75rem;
        width: min(410px, calc(100vw - 2rem));
        padding: .9rem 1rem;
        color: #fff;
        background: #10251a;
        border-left: 4px solid #28a745;
        border-radius: 12px;
        box-shadow: 0 12px 32px rgba(0, 0, 0, .24);
        opacity: 0;
        transform: translateY(10px);
        transition: opacity .2s ease, transform .2s ease;
        pointer-events: auto;
    }
    .position-save-toast.is-visible { opacity: 1; transform: translateY(0); }
    .position-save-toast.is-error { border-left-color: #ef4444; }
    .position-save-toast.is-error .position-save-toast__icon { background: #fecaca; color: #7f1d1d; }
    .position-save-toast__icon {
        flex: 0 0 30px;
        width: 30px;
        height: 30px;
        display: grid;
        place-items: center;
        color: #10251a;
        background: #86efac;
        border-radius: 50%;
        font-weight: 800;
    }
    .position-save-toast__message { flex: 1; font-weight: 600; font-size: .9rem; }
    .position-save-toast__close {
        border: 0;
        padding: 0 .25rem;
        color: rgba(255,255,255,.75);
        background: transparent;
        font-size: 1.25rem;
        line-height: 1;
    }
    @media (max-width: 991.98px) {
        .position-toolbar,
        .position-toolbar form,
        .position-toolbar .search-box,
        .position-toolbar .form-select,
        .position-toolbar .search-box input { width: 100%; }
    }
</style>

<div class="position-management-page">
<div id="positionSaveFeedback" class="alert d-none" role="status" aria-live="polite"></div>
<div class="page-hero fadeup">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-4 gap-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">HR
                Manager · Organization</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-briefcase me-2"
                    style="color:#BD9414;"></i>Position Management</h4>
            <p class="text-white-50 small mb-0 mt-2">Define job positions that appear in employee records and support clear organizational structure.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <div class="d-flex gap-2">
                <a class="btn btn-outline-light" href="evaluation-flow.php" target="_blank" rel="noopener"><i class="fas fa-sitemap me-1" aria-hidden="true"></i>Evaluation Flow</a>
                <button class="btn btn-head" onclick="openAddPositionModal('general')">
                    <i class="fas fa-plus me-1"></i>Add Position
                </button>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $positionCount; ?></div>
                        <div class="stat-label">Positions</div>
                    </div>
                    <i class="fas fa-briefcase stat-icon text-white-50"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $activePositionCount; ?></div>
                        <div class="stat-label">Active Positions</div>
                    </div>
                    <i class="fas fa-check-circle stat-icon" style="color:#28a745;"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $inactivePositionCount; ?></div>
                        <div class="stat-label">Inactive Positions</div>
                    </div>
                    <i class="fas fa-ban stat-icon" style="color:#6c757d;"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $employeesWithManagedPositions; ?></div>
                        <div class="stat-label">Employees Linked</div>
                    </div>
                    <i class="fas fa-users stat-icon" style="color:#17a2b8;"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="fadeup-2 mb-4">
    <div class="chart-card">
        <div class="cc-header">
            <div>
                <h5><i class="fas fa-briefcase me-2"></i>All Positions</h5>
                <small class="text-muted">These positions feed the employee job title dropdowns.</small>
            </div>
            <div class="position-toolbar">
                <form method="GET" class="d-flex align-items-center gap-2">
                    <select name="department" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Filter positions by department">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?php echo (int) $department['department_id']; ?>" <?php echo $selected_department === (int) $department['department_id'] ? 'selected' : ''; ?>>
                                <?php echo e($department['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <div class="search-box">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" class="form-control form-control-sm" id="searchPosition"
                        placeholder="Search positions...">
                </div>
            </div>
        </div>
        <div class="cc-body p-0">
            <!-- Desktop Table (hidden on mobile) -->
            <div class="table-responsive d-none d-lg-block">
                <table class="table table-hover responsive-position-table" id="positionTable">
                    <thead>
                        <tr>
                            <th>Position</th>
                            <th>Department</th>
                            <th>Rank</th>
                            <th>Head</th>
                            <th>Direct Report</th>
                            <th>Employees</th>
                            <th>Status</th>
                            <th style="min-width: 120px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($positionCount === 0): ?>
                            <tr>
                                <td colspan="8" class="text-center text-muted py-4">
                                    <i class="fas fa-briefcase fa-2x mb-2 d-block" style="opacity:0.3;"></i>
                                    No positions found for the selected department.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php while ($position = $positions->fetch_assoc()): ?>
                                <tr data-position-name="<?= e($position['job_title']) ?>">
                                    <td data-label="Position">
                                        <div class="d-flex align-items-center">
                                            <div class="rounded-circle me-2 text-white d-flex align-items-center justify-content-center"
                                                style="width:32px;height:32px;background:var(--primary-blue);font-size:0.8rem;">
                                                <i class="fas fa-id-badge" style="font-size:0.75rem;"></i>
                                            </div>
                                            <strong><?php echo e($position['job_title']); ?></strong>
                                        </div>
                                    </td>
                                    <td data-label="Department"><?php echo e($position['department_name'] ?: 'Unassigned'); ?>
                                    </td>
                                    <td data-label="Rank"><?php echo e($position['rank_name'] ?: 'Unassigned'); ?></td>
                                    <td data-label="Head">
                                        <?php if ((int) $position['is_head'] === 1): ?>
                                            <span class="badge bg-primary"><i class="fas fa-crown me-1"></i>Head</span>
                                        <?php else: ?>
                                            <span class="text-muted small">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Direct Report">
                                        <small><?php if (!empty($position['reports_to'])): ?>
                                            <?php echo e($position['reports_to_title'] ?: 'None'); ?>
                                        <?php else: ?>
                                            <span class="text-muted">None</span>
                                        <?php endif; ?></small>
                                    </td>
                                    <td data-label="Employees"><span
                                            class="badge bg-info"><?php echo (int) $position['employee_count']; ?></span></td>
                                    <td data-label="Status">
                                        <span
                                            class="badge <?php echo (int) $position['is_active'] === 1 ? 'bg-success' : 'bg-secondary'; ?>">
                                            <?php echo (int) $position['is_active'] === 1 ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td data-label="Actions">
                                        <div class="d-flex gap-1 align-items-center flex-nowrap">
                                            <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal"
                                                data-bs-target="#editPositionModal" onclick="openEditPositionModal(
                                                    <?php echo (int) $position['job_title_id']; ?>,
                                                    '<?php echo e(addslashes($position['job_title'])); ?>',
                                                    '<?php echo (int) ($position['department_id'] ?? 0); ?>',
                                                    '<?php echo (int) ($position['rank_category_id'] ?? 0); ?>',
                                                    '<?php echo (int) $position['is_active']; ?>',
                                                    '<?php echo (int) $position['is_head']; ?>',
                                                    '<?php echo (int) ($position['reports_to'] ?? 0); ?>'
                                                )">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal"
                                                data-bs-target="#deletePositionModal" onclick="setDeletePositionTarget(
                                                    <?php echo (int) $position['job_title_id']; ?>,
                                                    '<?php echo e(addslashes($position['job_title'])); ?>',
                                                    <?php echo (int) $position['employee_count']; ?>
                                                )">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile Card List (visible only on mobile) -->
            <div class="mobile-list-view d-block d-lg-none p-3">
                <div class="student-list">
                    <?php 
                    if ($positionCount === 0): ?>
                        <div class="text-center py-4 text-muted">No positions found for the selected department.</div>
                    <?php else:
                        $positions->data_seek(0);
                        while ($position = $positions->fetch_assoc()): ?>
                        <div class="student-item hr-mobile-card mb-3 p-3 bg-white rounded-3 shadow-sm border"
                             data-position-name="<?= e($position['job_title']) ?>"
                             data-position-id="<?php echo $position['job_title_id']; ?>"
                             style="flex-direction: column; align-items: stretch; width: 100%; box-sizing: border-box;">
                            
                            <!-- Header Row: Position Icon + Title + Head Badge | Actions -->
                            <div class="d-flex align-items-center justify-content-between pb-2 mb-2 border-bottom gap-2">
                                <div class="d-flex align-items-center gap-2.5" style="min-width: 0;">
                                    <div class="rounded-circle text-white d-flex align-items-center justify-content-center flex-shrink-0"
                                        style="width: 40px; height: 40px; background: var(--primary-blue, #2563eb); font-size: 0.95rem; font-weight: bold; box-shadow: 0 2px 4px rgba(0,0,0,0.08);">
                                        <i class="fas fa-id-badge"></i>
                                    </div>
                                    <div style="min-width: 0;">
                                        <h6 class="fw-bold mb-0 text-truncate" style="font-size: 0.92rem; color: #1c271b;">
                                            <?php echo e($position['job_title']); ?>
                                            <?php if ((int) $position['is_head'] === 1): ?>
                                                <span class="badge bg-primary ms-1" style="font-size: 0.65rem;"><i class="fas fa-crown me-1"></i>Head</span>
                                            <?php endif; ?>
                                        </h6>
                                        <small class="text-muted text-truncate d-block" style="font-size: 0.74rem;">
                                            <i class="fas fa-sitemap me-1 text-primary"></i><?php echo e($position['department_name'] ?: 'Unassigned'); ?> &bull; <i class="fas fa-layer-group me-1 text-secondary"></i><?php echo e($position['rank_name'] ?: 'Unassigned'); ?>
                                        </small>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                    <span class="badge <?php echo (int) $position['is_active'] === 1 ? 'bg-success' : 'bg-secondary'; ?>" style="font-size: 0.68rem;">
                                        <?php echo (int) $position['is_active'] === 1 ? 'Active' : 'Inactive'; ?>
                                    </span>
                                    <button class="btn btn-sm btn-outline-primary py-1 px-2 ms-1" data-bs-toggle="modal"
                                        data-bs-target="#editPositionModal" onclick="openEditPositionModal(
                                            <?php echo (int) $position['job_title_id']; ?>,
                                            '<?php echo e(addslashes($position['job_title'])); ?>',
                                            '<?php echo (int) ($position['department_id'] ?? 0); ?>',
                                            '<?php echo (int) ($position['rank_category_id'] ?? 0); ?>',
                                            '<?php echo (int) $position['is_active']; ?>',
                                            '<?php echo (int) $position['is_head']; ?>',
                                            '<?php echo (int) ($position['reports_to'] ?? 0); ?>'
                                        )">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <button class="btn btn-sm btn-outline-danger py-1 px-2" data-bs-toggle="modal"
                                        data-bs-target="#deletePositionModal" onclick="setDeletePositionTarget(
                                            <?php echo (int) $position['job_title_id']; ?>,
                                            '<?php echo e(addslashes($position['job_title'])); ?>',
                                            <?php echo (int) $position['employee_count']; ?>
                                        )">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Details Row: Reports To + Employees Count -->
                            <div class="d-flex justify-content-between align-items-center pt-1 text-muted small" style="font-size: 0.78rem;">
                                <span><i class="fas fa-level-up-alt me-1 text-info"></i>Reports to: <strong><?php echo !empty($position['reports_to']) ? e($position['reports_to_title'] ?: 'None') : 'None'; ?></strong></span>
                                <span class="badge bg-info" style="font-size:0.7rem;"><i class="fas fa-users me-1"></i><?php echo (int) $position['employee_count']; ?> Emps</span>
                            </div>
                        </div>
                        <?php endwhile;
                    endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>


<div class="modal fade pop-animated-modal" id="addPositionModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="add_position">
                <input type="hidden" name="return_department" value="<?php echo $selected_department; ?>">
                <div class="modal-header bg-primary text-white" id="addPositionModalHeader">
                    <h5 class="modal-title" id="addPositionModalTitle"><i class="fas fa-plus me-2"></i>Add Position</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Position Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="position_name" required
                            placeholder="e.g. Regional Manager">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Department</label>
                        <select class="form-select" name="department_id" id="addPositionDepartment">
                            <option value="">Select Department</option>
                            <?php foreach ($departments as $department): ?>
                                <option value="<?php echo (int) $department['department_id']; ?>">
                                    <?php echo e($department['department_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Rank</label>
                        <select class="form-select" name="rank_category_id">
                            <option value="">Select Rank</option>
                            <?php foreach ($rankCategories as $rank): ?>
                                <option value="<?php echo (int) $rank['rank_category_id']; ?>">
                                    <?php echo e($rank['rank_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3" id="addPositionReportsToContainer">
                        <label class="form-label">Direct Report (Reports To)</label>
                        <input type="hidden" name="reports_to" id="addPositionReportsTo">
                        <input type="text" class="form-control" id="addPositionReportsToInput"
                            list="addPositionReportsToOptions" autocomplete="off"
                            placeholder="Type to search positions in any department">
                        <datalist id="addPositionReportsToOptions">
                            <?php
                            foreach ($positionOptions as $p): ?>
                                <option data-position-id="<?php echo (int) $p['job_title_id']; ?>"
                                    value="<?php echo e($p['job_title'] . ' — ' . ($p['department_name'] ?: 'Unassigned')); ?>">
                                </option>
                            <?php endforeach; ?>
                        </datalist>
                        <div class="form-text">Search by position or department. Leave blank for no reporting line.</div>
                    </div>
                    <div class="d-flex gap-3">
                        <div class="form-check form-switch" id="addPositionHeadContainer">
                            <input class="form-check-input" type="checkbox" name="is_head" id="addPositionHead"
                                value="1">
                            <label class="form-check-label" for="addPositionHead">Is Head?</label>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="is_active" id="addPositionActive"
                                checked>
                            <label class="form-check-label" for="addPositionActive">Active Position</label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary" id="addPositionSubmitBtn">Add Position</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade pop-animated-modal" id="editPositionModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="edit_position">
                <input type="hidden" name="position_id" id="editPositionId">
                <input type="hidden" name="return_department" value="<?php echo $selected_department; ?>">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Position</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Position Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="position_name" id="editPositionName" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Department</label>
                        <select class="form-select" name="department_id" id="editPositionDepartment">
                            <option value="">Select Department</option>
                            <?php foreach ($departments as $department): ?>
                                <option value="<?php echo (int) $department['department_id']; ?>">
                                    <?php echo e($department['department_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Rank</label>
                        <select class="form-select" name="rank_category_id" id="editPositionRank">
                            <option value="">Select Rank</option>
                            <?php foreach ($rankCategories as $rank): ?>
                                <option value="<?php echo (int) $rank['rank_category_id']; ?>">
                                    <?php echo e($rank['rank_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Direct Report (Reports To)</label>
                        <input type="hidden" name="reports_to" id="editPositionReportsTo">
                        <input type="text" class="form-control" id="editPositionReportsToInput"
                            list="editPositionReportsToOptions" autocomplete="off"
                            placeholder="Type to search positions in any department">
                        <datalist id="editPositionReportsToOptions">
                            <?php
                            foreach ($positionOptions as $p): ?>
                                <option data-position-id="<?php echo (int) $p['job_title_id']; ?>"
                                    value="<?php echo e($p['job_title'] . ' — ' . ($p['department_name'] ?: 'Unassigned')); ?>">
                                </option>
                            <?php endforeach; ?>
                        </datalist>
                        <div class="form-text">Search by position or department. Leave blank for no reporting line.</div>
                    </div>
                    <div class="d-flex gap-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="is_head" id="editPositionHead">
                            <label class="form-check-label" for="editPositionHead">Is Head?</label>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="is_active" id="editPositionActive">
                            <label class="form-check-label" for="editPositionActive">Active Position</label>
                        </div>
                    </div>
                    <div id="editVpParticipation">
                        <input type="hidden" name="vp_year" value="<?= $vpYear+1 ?>">
                        <div class="mt-3" id="vacantVpParticipation" hidden>
                            <label class="form-check form-switch"><input class="form-check-input" type="checkbox" disabled> Annual participant (<?= $vpYear+1 ?> onward)</label>
                            <small class="text-muted">Vacant position</small>
                        </div>
                        <?php foreach ($vpRoster as $vp): $vpId = (int)$vp['employee_id']; ?>
                        <fieldset class="mt-3" data-vp-position="<?= (int)$vp['job_title_id'] ?>" hidden disabled>
                            <div><?= $vpYear ?>: <?= $vp['current_setting'] ? 'Participating' : 'Review only' ?></div>
                            <input type="hidden" name="vp_setting[<?= $vpId ?>]" value="0">
                            <label class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox"
                                name="vp_setting[<?= $vpId ?>]" value="1" <?= $vp['next_setting'] ? 'checked' : '' ?>> Annual participant (<?= $vpYear+1 ?> onward)</label>
                        </fieldset>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary w-100">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade pop-animated-modal" id="deletePositionModal" tabindex="-1">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="fas fa-trash me-2"></i>Delete Position</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center">
                <p>Delete <strong id="deletePositionName"></strong>?</p>
                <div id="deletePositionWarning" class="text-danger small"></div>
            </div>
            <div class="modal-footer justify-content-center">
                <a href="#" id="deletePositionConfirmBtn" class="btn btn-danger w-100">Delete</a>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/modal-pop-animation.php'; ?>

<script>
    function openEditPositionModal(id, name, departmentId, rankId, isActive, isHead, reportsTo) {
        document.querySelectorAll('#editVpParticipation fieldset').forEach(group => {
            group.hidden = group.disabled = Number(group.dataset.vpPosition) !== Number(id);
            const toggle = group.querySelector('input[type=checkbox]');
            toggle.checked = toggle.defaultChecked;
        });
        document.getElementById('vacantVpParticipation').hidden =
            !/^(VP |Vice President )/i.test(name.trim()) || !!document.querySelector('#editVpParticipation fieldset:not([hidden])');
        document.getElementById('editPositionId').value = id;
        document.getElementById('editPositionName').value = name;
        document.getElementById('editPositionDepartment').value = departmentId || '';
        document.getElementById('editPositionRank').value = rankId || '';
        document.getElementById('editPositionActive').checked = Number(isActive) === 1;
        document.getElementById('editPositionHead').checked = Number(isHead) === 1;

        const reportsToOption = document.querySelector(`#editPositionReportsToOptions option[data-position-id="${Number(reportsTo)}"]`);
        document.getElementById('editPositionReportsToInput').value = reportsToOption?.value || '';
        syncReportsToInput('editPositionReportsToInput', 'editPositionReportsTo', 'editPositionReportsToOptions');
    }

    function openAddPositionModal(type) {
        const modal = new bootstrap.Modal(document.getElementById('addPositionModal'));
        const title = document.getElementById('addPositionModalTitle');
        const header = document.getElementById('addPositionModalHeader');
        const submitBtn = document.getElementById('addPositionSubmitBtn');
        const isHeadCheckbox = document.getElementById('addPositionHead');
        const isHeadContainer = document.getElementById('addPositionHeadContainer');
        const reportsToContainer = document.getElementById('addPositionReportsToContainer');
        // Reset form
        document.getElementById('addPositionModal').querySelector('form').reset();

        if (type === 'general') {
            title.innerHTML = '<i class="fas fa-plus me-2"></i>Add Position';
            header.className = 'modal-header modal-header-head';
            submitBtn.className = 'btn btn-head w-100';
            isHeadCheckbox.checked = false;
            isHeadContainer.style.display = 'block';
            reportsToContainer.style.display = 'block';
        } else {
            title.innerHTML = '<i class="fas fa-users me-2"></i>Add to Direct Report';
            header.className = 'modal-header modal-header-staff';
            submitBtn.className = 'btn btn-staff w-100';
            isHeadCheckbox.checked = false;
            isHeadContainer.style.display = 'none';
            // Show "Reports To" for staff
            reportsToContainer.style.display = 'block';
        }

        modal.show();
    }

    function setDeletePositionTarget(id, name, employeeCount) {
        document.getElementById('deletePositionName').textContent = name;
        const warning = document.getElementById('deletePositionWarning');
        const button = document.getElementById('deletePositionConfirmBtn');

        if (employeeCount > 0) {
            warning.innerHTML = `<i class="fas fa-exclamation-triangle me-1"></i>Cannot delete because ${employeeCount} employee(s) are using this position.`;
            button.classList.add('disabled');
            button.href = '#';
        } else {
            warning.textContent = 'This action cannot be undone.';
            button.classList.remove('disabled');
            button.href = '?delete_position=' + id;
        }
    }

    function filterPositions(event) {
        const prefix = event.target.value.trim().toLowerCase();
        document.querySelectorAll('.position-management-page [data-position-name]').forEach(item => {
            item.classList.toggle('d-none', !item.dataset.positionName.toLowerCase().startsWith(prefix));
        });
        applyZebraStriping('#positionTable');
    }

    function syncReportsToInput(inputId, hiddenId, listId) {
        const input = document.getElementById(inputId);
        const hidden = document.getElementById(hiddenId);
        const list = document.getElementById(listId);
        if (!input || !hidden || !list) return;

        const normalizedValue = input.value.trim().toLocaleLowerCase();
        const matchedOption = Array.from(list.options).find(option =>
            option.value.trim().toLocaleLowerCase() === normalizedValue
        );
        hidden.value = matchedOption ? matchedOption.dataset.positionId : '';
        input.setCustomValidity(input.value.trim() !== '' && !matchedOption
            ? 'Select a position from the searchable suggestions, or clear the field.'
            : '');
    }

    function showPositionSaveToast(message, type = 'success') {
        let stack = document.querySelector('.position-save-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'position-save-toast-stack';
            stack.setAttribute('role', 'region');
            stack.setAttribute('aria-label', 'Position save notifications');
            stack.setAttribute('aria-live', 'polite');
            document.body.appendChild(stack);
        }

        const toast = document.createElement('div');
        toast.className = 'position-save-toast' + (type === 'danger' ? ' is-error' : '');
        toast.setAttribute('role', type === 'danger' ? 'alert' : 'status');
        const icon = document.createElement('span');
        icon.className = 'position-save-toast__icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = type === 'danger' ? '!' : '\u2713';
        const text = document.createElement('span');
        text.className = 'position-save-toast__message';
        text.textContent = message;
        const close = document.createElement('button');
        close.className = 'position-save-toast__close';
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';

        const dismiss = () => {
            toast.classList.remove('is-visible');
            window.setTimeout(() => toast.remove(), 220);
        };
        close.addEventListener('click', dismiss);
        toast.append(icon, text, close);
        stack.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('is-visible'));
        window.setTimeout(dismiss, 5000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.getElementById('searchPosition').addEventListener('input', filterPositions);

        document.querySelectorAll('#addPositionModal form, #editPositionModal form').forEach(form => {
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const submitButton = form.querySelector('[type="submit"]');
                const feedback = document.getElementById('positionSaveFeedback');
                const originalButtonHtml = submitButton?.innerHTML;
                const reportsToInput = form.querySelector('input[list]');
                if (reportsToInput) {
                    const listId = reportsToInput.getAttribute('list');
                    const hiddenId = reportsToInput.id.replace(/Input$/, '');
                    syncReportsToInput(reportsToInput.id, hiddenId, listId);
                }
                if (submitButton) {
                    submitButton.disabled = true;
                    submitButton.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Saving...';
                }

                try {
                    const saveUrl = new URL(window.location.href);
                    saveUrl.hash = '';
                    const response = await fetch(saveUrl.href, {
                        method: 'POST',
                        body: new FormData(form),
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        credentials: 'same-origin'
                    });
                    const responseText = await response.text();
                    let result;
                    try {
                        result = JSON.parse(responseText);
                    } catch (parseError) {
                        throw new Error(`The save request returned an unexpected response (HTTP ${response.status} from ${response.url}).`);
                    }
                    if (!response.ok || result.type !== 'success') {
                        showPositionSaveToast(result.message || 'The position could not be saved.', 'danger');
                        return;
                    }

                    feedback.className = 'alert d-none';
                    feedback.textContent = '';
                    showPositionSaveToast(result.message);

                    bootstrap.Modal.getInstance(form.closest('.modal'))?.hide();
                    const pageResponse = await fetch(window.location.href, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                        cache: 'no-store'
                    });
                    const pageHtml = await pageResponse.text();
                    const refreshedPage = new DOMParser().parseFromString(pageHtml, 'text/html');
                    ['#positionTable', '.mobile-list-view', '#editVpParticipation'].forEach(selector => {
                        const current = document.querySelector(selector);
                        const refreshed = refreshedPage.querySelector(selector);
                        if (current && refreshed) current.replaceWith(refreshed);
                    });
                    const currentStats = document.querySelectorAll('.stat-value');
                    const refreshedStats = refreshedPage.querySelectorAll('.stat-value');
                    currentStats.forEach((stat, index) => {
                        if (refreshedStats[index]) stat.textContent = refreshedStats[index].textContent;
                    });
                    const searchInput = document.getElementById('searchPosition');
                    if (searchInput) searchInput.dispatchEvent(new Event('input', { bubbles: true }));
                } catch (error) {
                    showPositionSaveToast(error.message || 'Could not save the position. Please try again.', 'danger');
                } finally {
                    if (submitButton) {
                        submitButton.disabled = false;
                        submitButton.innerHTML = originalButtonHtml;
                    }
                }
            });
        });

        [
            ['addPositionReportsToInput', 'addPositionReportsTo', 'addPositionReportsToOptions'],
            ['editPositionReportsToInput', 'editPositionReportsTo', 'editPositionReportsToOptions']
        ].forEach(([inputId, hiddenId, listId]) => {
            const input = document.getElementById(inputId);
            if (!input) return;
            const sync = () => syncReportsToInput(inputId, hiddenId, listId);
            input.addEventListener('input', sync);
            input.addEventListener('change', sync);
            sync();
        });
    });
</script>

</div>

<?php require_once '../includes/footer.php'; ?>
