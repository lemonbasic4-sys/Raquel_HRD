<?php
$page_title = 'Printable Reports';
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
require_once '../includes/manager-reports-data.php';
require_once '../includes/header.php';

$reportCatalog = managerReportCatalog();
$firstReportKey = array_key_first($reportCatalog);
$branches = $conn->query("SELECT branch_id, branch_name FROM branches WHERE is_active = 1 AND deleted_at IS NULL ORDER BY branch_name");
$departments = $conn->query("SELECT department_id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
$recentExports = managerGetRecentReportExports($conn, 5);

$jsMeta = [];
foreach ($reportCatalog as $key => $item) {
    $jsMeta[$key] = [
        'label' => $item['label'],
        'dateLabel' => $item['date_label'],
    ];
}
?>

<div class="reports-module">
    <div class="page-hero fadeup">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-4 gap-3">
            <div>
                <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">HR Manager · Reports</div>
                <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-print me-2" style="color:#BD9414;"></i>Printable Reports</h4>
                <p class="text-white-50 small mb-0 mt-2">Generate, preview, customize columns, print, and export HR reports across the entire organization.</p>
            </div>
            <div style="color:rgba(255,255,255,.6);font-size:.8rem;">
                <i class="fas fa-sync-alt me-1"></i>Data as of <?php echo date('F d, Y'); ?>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value"><?php echo count($reportCatalog); ?></div>
                            <div class="stat-label">Report Types</div>
                        </div>
                        <i class="fas fa-layer-group stat-icon text-white-50"></i>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value">Dynamic</div>
                            <div class="stat-label">Smart Filters</div>
                        </div>
                        <i class="fas fa-filter stat-icon" style="color:#BD9414;"></i>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value">A4 / Long</div>
                            <div class="stat-label">Print Layouts</div>
                        </div>
                        <i class="fas fa-print stat-icon" style="color:#6ea8fe;"></i>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value">CSV / PDF</div>
                            <div class="stat-label">Audited Exports</div>
                        </div>
                        <i class="fas fa-file-export stat-icon" style="color:#28a745;"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <form id="reportForm" class="fadeup-1">
        <input type="hidden" name="report_type" id="reportType" value="<?php echo e($firstReportKey); ?>">
        <input type="hidden" name="cols" id="selectedColsInput" value="">

        <div class="report-builder-grid mb-4">
            <section class="content-card report-picker-card">
                <div class="card-header">
                    <h5><i class="fas fa-layer-group me-2"></i>Report Type</h5>
                    <span class="report-step-badge">1</span>
                </div>
                <div class="card-body">
                    <div class="report-type-list" id="reportTypeCards">
                        <?php foreach ($reportCatalog as $key => $item): ?>
                            <button type="button"
                                    class="report-type-card<?php echo $key === $firstReportKey ? ' active' : ''; ?>"
                                    data-type="<?php echo e($key); ?>"
                                    id="card-<?php echo e($key); ?>">
                                <span class="rtc-icon"><i class="<?php echo e($item['icon']); ?>"></i></span>
                                <span class="rtc-info">
                                    <strong><?php echo e($item['label']); ?></strong>
                                    <small><?php echo e($item['short']); ?></small>
                                </span>
                                <span class="rtc-check"><i class="fas fa-check"></i></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>

            <section class="content-card report-filter-card">
                <div class="card-header">
                    <h5><i class="fas fa-sliders-h me-2"></i>Filters</h5>
                    <span class="report-step-badge">2</span>
                </div>
                <div class="card-body">
                    <div class="report-selected-summary mb-3">
                        <div>
                            <span class="text-muted small d-block">Selected report</span>
                            <strong id="selectedReportName"><?php echo e($reportCatalog[$firstReportKey]['label']); ?></strong>
                        </div>
                        <span class="report-format-pill"><i class="fas fa-print me-1"></i>Print / CSV / PDF</span>
                    </div>

                    <div id="filterErrorAlert" class="alert alert-warning py-2 px-3 small mb-3" style="display:none;" role="alert"></div>

                    <div class="row g-3">
                        <div class="col-lg-4 col-md-12">
                            <label class="form-label" for="filterKeyword">Search Keyword</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                                <input type="text" class="form-control" name="keyword" id="filterKeyword" placeholder="Name, Company ID, position...">
                            </div>
                        </div>

                        <div class="col-lg-4 col-md-6">
                            <label class="form-label" for="filterBranch">Branch</label>
                            <select class="form-select" name="branch_id" id="filterBranch">
                                <option value="">All Branches</option>
                                <?php while ($b = $branches->fetch_assoc()): ?>
                                    <option value="<?php echo (int) $b['branch_id']; ?>"><?php echo e($b['branch_name']); ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <div class="col-lg-4 col-md-6">
                            <label class="form-label" for="filterDepartment">Department</label>
                            <select class="form-select" name="department" id="filterDepartment">
                                <option value="">All Departments</option>
                                <?php while ($d = $departments->fetch_assoc()): ?>
                                    <option value="<?php echo (int) $d['department_id']; ?>"><?php echo e($d['department_name']); ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <!-- Context-aware extra filters -->
                        <div class="col-lg-3 col-md-6 extra-filter-group" data-reports="employee_masterlist">
                            <label class="form-label" for="filterEmploymentStatus">Employment Status</label>
                            <select class="form-select" name="employment_status" id="filterEmploymentStatus">
                                <option value="">All Statuses</option>
                                <option value="Regular">Regular</option>
                                <option value="Probationary">Probationary</option>
                                <option value="Project Based">Project Based</option>
                                <option value="OJT">OJT</option>
                                <option value="Trainee">Trainee</option>
                            </select>
                        </div>

                        <div class="col-lg-3 col-md-6 extra-filter-group" data-reports="performance_summary" style="display:none;">
                            <label class="form-label" for="filterPerformanceLevel">Performance Level</label>
                            <select class="form-select" name="performance_level" id="filterPerformanceLevel">
                                <option value="">All Levels</option>
                                <option value="Outstanding">Outstanding</option>
                                <option value="Exceeds Expectations">Exceeds Expectations</option>
                                <option value="Meets Expectations">Meets Expectations</option>
                                <option value="Needs Improvement">Needs Improvement</option>
                            </select>
                        </div>

                        <div class="col-lg-3 col-md-6 extra-filter-group" data-reports="performance_summary,pending_approvals" style="display:none;">
                            <label class="form-label" for="filterEvaluationType">Evaluation Type</label>
                            <select class="form-select" name="evaluation_type" id="filterEvaluationType">
                                <option value="">All Types</option>
                                <option value="Initial">Initial</option>
                                <option value="Final">Final</option>
                                <option value="Quarterly">Quarterly</option>
                                <option value="Annual">Annual</option>
                            </select>
                        </div>

                        <div class="col-lg-3 col-md-6 extra-filter-group" data-reports="career_movements" style="display:none;">
                            <label class="form-label" for="filterMovementType">Movement Type</label>
                            <select class="form-select" name="movement_type" id="filterMovementType">
                                <option value="">All Movement Types</option>
                                <option value="Promotion">Promotion</option>
                                <option value="Transfer">Transfer</option>
                                <option value="Demotion">Demotion</option>
                                <option value="Role Change">Role Change</option>
                            </select>
                        </div>

                        <div class="col-lg-3 col-md-6 extra-filter-group" data-reports="career_movements" style="display:none;">
                            <label class="form-label" for="filterApprovalStatus">Approval Status</label>
                            <select class="form-select" name="approval_status" id="filterApprovalStatus">
                                <option value="">All Statuses</option>
                                <option value="Pending">Pending</option>
                                <option value="Approved">Approved</option>
                                <option value="Rejected">Rejected</option>
                            </select>
                        </div>

                        <div class="col-lg-3 col-md-6 extra-filter-group" data-reports="succession_endorsements" style="display:none;">
                            <label class="form-label" for="filterEndorsementStatus">Endorsement Status</label>
                            <select class="form-select" name="endorsement_status" id="filterEndorsementStatus">
                                <option value="">All Statuses</option>
                                <option value="Pending HR Review">Pending HR Review</option>
                                <option value="Pending CEO Approval">Pending CEO Approval</option>
                                <option value="Approved">Approved</option>
                                <option value="Returned">Returned</option>
                                <option value="Rejected">Rejected</option>
                            </select>
                        </div>

                        <div class="col-lg-3 col-md-6" id="dateFromGroup">
                            <label class="form-label" for="filterDateFrom" id="dateFromLabel">Hire Date From</label>
                            <input type="date" class="form-control" name="date_from" id="filterDateFrom">
                        </div>

                        <div class="col-lg-3 col-md-6" id="dateToGroup">
                            <label class="form-label" for="filterDateTo" id="dateToLabel">Hire Date To</label>
                            <input type="date" class="form-control" name="date_to" id="filterDateTo">
                        </div>

                        <div class="col-12">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="small text-muted me-1">Quick range:</span>
                                <div class="report-date-presets">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-preset="this_month">This Month</button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-preset="this_quarter">This Quarter</button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-preset="this_year">This Year</button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-preset="all">All Dates</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="report-filter-actions mt-3">
                        <button class="btn btn-outline-secondary" type="button" id="btnResetFilters">
                            <i class="fas fa-undo me-1"></i>Reset Filters
                        </button>
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-outline-dark" type="button" id="btnQuickPrint">
                                <i class="fas fa-print me-1"></i>Open Print View
                            </button>
                            <button type="submit" class="btn report-btn-primary" id="btnGeneratePreview">
                                <i class="fas fa-search me-1"></i>Generate Preview
                            </button>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </form>

    <div class="report-stale-banner mb-3" id="staleBanner" style="display:none;">
        <i class="fas fa-info-circle me-2"></i>
        <span>Filters or report type changed. Click <strong>Generate Preview</strong> to refresh the table below.</span>
    </div>

    <div class="report-action-bar mb-3" id="reportActionBar" style="display:none;">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="report-result-badge">
                    <i class="fas fa-table me-1"></i><span id="rowCount">0</span> records
                </span>
                <span class="report-scope-badge" id="reportScopeText">All branches and departments</span>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button class="btn btn-outline-secondary btn-sm" id="btnToggleCols" type="button" data-bs-toggle="collapse" data-bs-target="#columnTogglePanel">
                    <i class="fas fa-columns me-1"></i>Columns
                </button>
                <button class="btn btn-dark btn-sm" id="btnPrintView" type="button">
                    <i class="fas fa-print me-1"></i>Print View
                </button>
                <button class="btn btn-success btn-sm" id="btnExportCSV" type="button">
                    <i class="fas fa-file-csv me-1"></i>CSV
                </button>
                <button class="btn btn-danger btn-sm" id="btnExportPDF" type="button">
                    <i class="fas fa-file-pdf me-1"></i>PDF
                </button>
            </div>
        </div>
        <div class="collapse mt-2 pt-2 border-top" id="columnTogglePanel">
            <div class="d-flex flex-wrap align-items-center gap-3 small">
                <span class="fw-semibold text-muted">Show columns (applies to Preview, Print, CSV &amp; PDF):</span>
                <div id="columnCheckboxes" class="d-flex flex-wrap gap-3"></div>
                <button type="button" class="btn btn-sm btn-primary py-0 px-2" id="btnApplyColumns">Apply Columns</button>
            </div>
        </div>
    </div>

    <div class="content-card mb-4" id="previewCard" style="display:none;">
        <div class="card-header">
            <h5><i class="fas fa-eye me-2"></i>Preview</h5>
            <span class="badge bg-info" id="reportTypeBadge"><?php echo e($reportCatalog[$firstReportKey]['label']); ?></span>
        </div>
        <div class="card-body p-0">
            <div id="reportPreviewArea"></div>
        </div>
    </div>

    <div class="report-loading-overlay" id="loadingOverlay" style="display:none;">
        <div class="report-spinner">
            <div class="spinner-border text-success" role="status"></div>
            <p class="mt-3 mb-0 text-muted">Generating report...</p>
        </div>
    </div>

    <div class="content-card report-empty-state mb-4" id="emptyState">
        <div class="card-body">
            <div class="empty-state-icon">
                <i class="fas fa-file-alt"></i>
            </div>
            <div>
                <h5>Ready to generate</h5>
                <p class="mb-0 text-muted">Choose a report, apply optional filters, then preview, print, or export it as CSV or PDF.</p>
            </div>
        </div>
    </div>

    <?php if (!empty($recentExports)): ?>
        <section class="content-card fadeup-2">
            <div class="card-header">
                <h5><i class="fas fa-history me-2"></i>Recent Generated Reports</h5>
                <span class="text-muted small">Last <?php echo count($recentExports); ?> actions</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0 small">
                        <thead>
                            <tr>
                                <th class="ps-3">Action</th>
                                <th>Details</th>
                                <th>By</th>
                                <th class="pe-3 text-end">Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentExports as $log): ?>
                                <tr>
                                    <td class="ps-3">
                                        <span class="badge <?php echo $log['action_type'] === 'Print' ? 'bg-dark' : 'bg-success'; ?>">
                                            <?php echo e($log['action_type']); ?>
                                        </span>
                                    </td>
                                    <td class="report-recent-details"><?php echo e($log['details'] ?? 'Report action'); ?></td>
                                    <td><?php echo e($log['full_name'] ?? 'System'); ?></td>
                                    <td class="pe-3 text-end text-muted"><?php echo e(date('M d, Y h:i A', strtotime($log['timestamp']))); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const BASE = '<?php echo BASE_URL; ?>';
    const reportMeta = <?php echo json_encode($jsMeta); ?>;
    const defaultType = '<?php echo e($firstReportKey); ?>';

    const reportTypeCards = document.querySelectorAll('.report-type-card');
    const extraFilterGroups = document.querySelectorAll('.extra-filter-group');
    const reportTypeInput = document.getElementById('reportType');
    const selectedColsInput = document.getElementById('selectedColsInput');
    const columnCheckboxes = document.getElementById('columnCheckboxes');
    const reportForm = document.getElementById('reportForm');
    const previewCard = document.getElementById('previewCard');
    const previewArea = document.getElementById('reportPreviewArea');
    const actionBar = document.getElementById('reportActionBar');
    const staleBanner = document.getElementById('staleBanner');
    const filterErrorAlert = document.getElementById('filterErrorAlert');
    const emptyState = document.getElementById('emptyState');
    const loadingOverlay = document.getElementById('loadingOverlay');
    const reportTypeBadge = document.getElementById('reportTypeBadge');
    const selectedReportName = document.getElementById('selectedReportName');
    const reportScopeText = document.getElementById('reportScopeText');
    const rowCountEl = document.getElementById('rowCount');
    const dateFromInput = document.getElementById('filterDateFrom');
    const dateToInput = document.getElementById('filterDateTo');
    const dateFromLabel = document.getElementById('dateFromLabel');
    const dateToLabel = document.getElementById('dateToLabel');

    let hasGeneratedPreview = false;

    function showFilterError(message) {
        if (!message) {
            filterErrorAlert.style.display = 'none';
            filterErrorAlert.textContent = '';
            return;
        }
        filterErrorAlert.textContent = message;
        filterErrorAlert.style.display = 'block';
    }

    function markPreviewStale() {
        if (hasGeneratedPreview && previewCard.style.display !== 'none') {
            staleBanner.style.display = 'block';
        }
    }

    function validateDates() {
        const from = dateFromInput.value;
        const to = dateToInput.value;
        if (from && to && from > to) {
            showFilterError('Date From cannot be later than Date To. Please adjust your date range.');
            return false;
        }
        showFilterError('');
        return true;
    }

    function renderMessageState(message, isError) {
        previewArea.innerHTML = '';
        const wrap = document.createElement('div');
        wrap.className = 'report-message-state ' + (isError ? 'text-danger' : 'text-muted');
        const icon = document.createElement('i');
        icon.className = isError ? 'fas fa-times-circle' : 'fas fa-exclamation-triangle';
        const span = document.createElement('span');
        span.textContent = message;
        wrap.appendChild(icon);
        wrap.appendChild(span);
        previewArea.appendChild(wrap);
        previewCard.style.display = 'block';
    }

    function renderColumnToggles(allColumns, visibleColumns) {
        columnCheckboxes.innerHTML = '';
        if (!allColumns) return;
        Object.keys(allColumns).forEach(key => {
            if (key === 'number') return;
            const wrap = document.createElement('label');
            wrap.className = 'form-check form-check-inline mb-0';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.className = 'form-check-input col-toggle-cb';
            input.value = key;
            input.checked = !visibleColumns || visibleColumns.includes(key);
            const span = document.createElement('span');
            span.className = 'form-check-label';
            span.textContent = allColumns[key];
            wrap.appendChild(input);
            wrap.appendChild(span);
            columnCheckboxes.appendChild(wrap);
        });
    }

    function syncSelectedColumns() {
        const cbs = document.querySelectorAll('.col-toggle-cb');
        if (!cbs.length) {
            selectedColsInput.value = '';
            return;
        }
        const checked = Array.from(cbs).filter(cb => cb.checked).map(cb => cb.value);
        selectedColsInput.value = checked.length ? checked.join(',') : '';
    }

    function updateExtraFilters(type) {
        extraFilterGroups.forEach(group => {
            const allowed = (group.dataset.reports || '').split(',').map(s => s.trim());
            const show = allowed.includes(type);
            group.style.display = show ? '' : 'none';
            const field = group.querySelector('select, input');
            if (field) {
                field.disabled = !show;
                if (!show) {
                    field.value = '';
                }
            }
        });
    }

    function updateSelectedReport(type) {
        const meta = reportMeta[type] || { label: type, dateLabel: 'Date' };
        reportTypeInput.value = type;
        selectedColsInput.value = '';
        selectedReportName.textContent = meta.label;
        reportTypeBadge.textContent = meta.label;
        dateFromLabel.textContent = meta.dateLabel + ' From';
        dateToLabel.textContent = meta.dateLabel + ' To';
        updateExtraFilters(type);
        markPreviewStale();
    }

    function toIsoDate(d) {
        const pad = n => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }

    function applyDatePreset(preset) {
        const now = new Date();
        if (preset === 'all') {
            dateFromInput.value = '';
            dateToInput.value = '';
        } else if (preset === 'this_month') {
            dateFromInput.value = toIsoDate(new Date(now.getFullYear(), now.getMonth(), 1));
            dateToInput.value = toIsoDate(new Date(now.getFullYear(), now.getMonth() + 1, 0));
        } else if (preset === 'this_quarter') {
            const qStart = Math.floor(now.getMonth() / 3) * 3;
            dateFromInput.value = toIsoDate(new Date(now.getFullYear(), qStart, 1));
            dateToInput.value = toIsoDate(new Date(now.getFullYear(), qStart + 3, 0));
        } else if (preset === 'this_year') {
            dateFromInput.value = toIsoDate(new Date(now.getFullYear(), 0, 1));
            dateToInput.value = toIsoDate(new Date(now.getFullYear(), 11, 31));
        }
        validateDates();
        markPreviewStale();
    }

    function currentQueryString() {
        syncSelectedColumns();
        const formData = new FormData(reportForm);
        return new URLSearchParams(formData).toString();
    }

    function fetchPreview() {
        if (!validateDates()) {
            return;
        }
        syncSelectedColumns();
        const formData = new FormData(reportForm);
        emptyState.style.display = 'none';
        staleBanner.style.display = 'none';
        loadingOverlay.style.display = 'flex';
        previewCard.style.display = 'none';
        actionBar.style.display = 'none';

        fetch(BASE + '/manager/ajax/generate-report.php', {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(data => {
            loadingOverlay.style.display = 'none';
            hasGeneratedPreview = true;
            if (data.success) {
                previewArea.innerHTML = data.html;
                previewCard.style.display = 'block';
                actionBar.style.display = 'block';
                rowCountEl.textContent = data.count || 0;
                reportScopeText.textContent = data.scope || 'All branches and departments';
                renderColumnToggles(data.all_columns, data.visible_columns);
                previewCard.style.animation = 'fadeSlideUp 0.4s ease';
                actionBar.style.animation = 'fadeSlideUp 0.3s ease';
                return;
            }
            renderMessageState(data.message || 'No results found.', false);
        })
        .catch(() => {
            loadingOverlay.style.display = 'none';
            hasGeneratedPreview = true;
            renderMessageState('An error occurred while generating the report.', true);
        });
    }

    function openPrintView() {
        if (!validateDates()) {
            return;
        }
        window.open(BASE + '/manager/print-report.php?' + currentQueryString(), '_blank', 'noopener');
    }

    function exportReport(exportType) {
        if (!validateDates()) {
            return;
        }
        syncSelectedColumns();
        const formData = new FormData(reportForm);
        formData.append('export_type', exportType);
        window.location.href = BASE + '/manager/export-report.php?' + new URLSearchParams(formData).toString();
    }

    reportTypeCards.forEach(card => {
        card.addEventListener('click', function() {
            reportTypeCards.forEach(item => item.classList.remove('active'));
            this.classList.add('active');
            updateSelectedReport(this.dataset.type);
        });
    });

    document.querySelectorAll('[data-preset]').forEach(btn => {
        btn.addEventListener('click', () => applyDatePreset(btn.dataset.preset));
    });

    reportForm.querySelectorAll('select, input').forEach(el => {
        el.addEventListener('change', () => {
            validateDates();
            markPreviewStale();
        });
    });

    updateSelectedReport(defaultType);

    reportForm.addEventListener('submit', function(e) {
        e.preventDefault();
        fetchPreview();
    });

    document.getElementById('btnApplyColumns').addEventListener('click', fetchPreview);
    document.getElementById('btnQuickPrint').addEventListener('click', openPrintView);
    document.getElementById('btnPrintView').addEventListener('click', openPrintView);
    document.getElementById('btnExportCSV').addEventListener('click', () => exportReport('csv'));
    document.getElementById('btnExportPDF').addEventListener('click', () => exportReport('pdf'));

    document.getElementById('btnResetFilters').addEventListener('click', function() {
        reportForm.reset();
        selectedColsInput.value = '';
        columnCheckboxes.innerHTML = '';
        showFilterError('');
        staleBanner.style.display = 'none';
        hasGeneratedPreview = false;
        reportTypeCards.forEach(item => item.classList.remove('active'));
        document.getElementById('card-' + defaultType).classList.add('active');
        updateSelectedReport(defaultType);
        previewCard.style.display = 'none';
        actionBar.style.display = 'none';
        emptyState.style.display = 'block';
    });
});
</script>

<?php require_once '../includes/footer.php'; ?>
