<?php
// Shared active workforce gender breakdown by department for HR Manager and HR Supervisor Analytics.
$deptGenderRows = [];
$deptGenderSql = "
    SELECT d.department_id,
           d.department_name,
           COALESCE(SUM(CASE WHEN e.gender = 'Male' THEN 1 ELSE 0 END), 0) AS male_count,
           COALESCE(SUM(CASE WHEN e.gender = 'Female' THEN 1 ELSE 0 END), 0) AS female_count,
           COALESCE(SUM(CASE WHEN e.gender IN ('Other', 'Preferred not to say') THEN 1 ELSE 0 END), 0) AS other_count,
           COALESCE(SUM(CASE WHEN e.employee_id IS NOT NULL AND (e.gender IS NULL OR e.gender = '') THEN 1 ELSE 0 END), 0) AS unspecified_count,
           COUNT(e.employee_id) AS total_count
    FROM departments d
    LEFT JOIN employees e
        ON e.department_id = d.department_id
       AND e.is_active = 1
       AND e.deleted_at IS NULL
    WHERE d.is_active = 1 AND d.deleted_at IS NULL
    GROUP BY d.department_id, d.department_name
    ORDER BY total_count DESC, d.department_name ASC
";
$deptGenderRes = $conn->query($deptGenderSql);
if ($deptGenderRes) {
    while ($row = $deptGenderRes->fetch_assoc()) {
        $deptGenderRows[] = [
            'department_id'     => (int) $row['department_id'],
            'department_name'   => $row['department_name'],
            'male_count'        => (int) $row['male_count'],
            'female_count'      => (int) $row['female_count'],
            'other_count'       => (int) $row['other_count'],
            'unspecified_count' => (int) $row['unspecified_count'],
            'total_count'       => (int) $row['total_count'],
        ];
    }
}

// Include active employees without an active department assignment so totals match active workforce.
$unassignedDeptRes = $conn->query("
    SELECT COALESCE(SUM(CASE WHEN e.gender = 'Male' THEN 1 ELSE 0 END), 0) AS male_count,
           COALESCE(SUM(CASE WHEN e.gender = 'Female' THEN 1 ELSE 0 END), 0) AS female_count,
           COALESCE(SUM(CASE WHEN e.gender IN ('Other', 'Preferred not to say') THEN 1 ELSE 0 END), 0) AS other_count,
           COALESCE(SUM(CASE WHEN e.gender IS NULL OR e.gender = '' THEN 1 ELSE 0 END), 0) AS unspecified_count,
           COUNT(e.employee_id) AS total_count
    FROM employees e
    LEFT JOIN departments d ON d.department_id = e.department_id
    WHERE e.is_active = 1
      AND e.deleted_at IS NULL
      AND (e.department_id IS NULL OR d.department_id IS NULL OR d.is_active = 0 OR d.deleted_at IS NOT NULL)
");
if ($unassignedDeptRes && ($unassignedRow = $unassignedDeptRes->fetch_assoc()) && (int) $unassignedRow['total_count'] > 0) {
    $deptGenderRows[] = [
        'department_id'     => 0,
        'department_name'   => 'Unassigned / Inactive Dept',
        'male_count'        => (int) $unassignedRow['male_count'],
        'female_count'      => (int) $unassignedRow['female_count'],
        'other_count'       => (int) $unassignedRow['other_count'],
        'unspecified_count' => (int) $unassignedRow['unspecified_count'],
        'total_count'       => (int) $unassignedRow['total_count'],
    ];
}

$deptGenderTotalMale        = array_sum(array_column($deptGenderRows, 'male_count'));
$deptGenderTotalFemale      = array_sum(array_column($deptGenderRows, 'female_count'));
$deptGenderTotalOther       = array_sum(array_column($deptGenderRows, 'other_count'));
$deptGenderTotalUnspecified = array_sum(array_column($deptGenderRows, 'unspecified_count'));
$deptGenderOtherCombined    = $deptGenderTotalOther + $deptGenderTotalUnspecified;
$deptGenderGrandTotal       = array_sum(array_column($deptGenderRows, 'total_count'));
$deptGenderHasOther         = $deptGenderOtherCombined > 0;
?>
<style>
.dept-gender-badges { display:flex; flex-wrap:wrap; align-items:center; gap:6px; }
.dept-gender-pill { font-size:.7rem; font-weight:700; padding:4px 9px; border-radius:20px; white-space:nowrap; }
.dept-gender-pill--male { background:rgba(56,111,164,.12); color:#386FA4; }
.dept-gender-pill--female { background:rgba(233,79,55,.12); color:#E94F37; }
.dept-gender-pill--other { background:rgba(68,187,164,.14); color:#287f65; }
.dept-gender-table-wrap { max-height:350px; overflow:auto; border:1px solid #eef2e8; border-radius:10px; }
.dept-gender-table { margin-bottom:0; font-size:.78rem; }
.dept-gender-table thead th { position:sticky; top:0; z-index:2; background:#f7faf4; color:#294306; font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.4px; border-bottom:1px solid #e2eadb; white-space:nowrap; }
.dept-gender-table tfoot td { position:sticky; bottom:0; z-index:2; background:#f7faf4; border-top:2px solid #dce6d3; font-weight:800; color:#1a2e06; }
.dept-gender-name { font-weight:600; color:#263626; }
.dept-gender-split { display:flex; height:5px; width:100%; max-width:140px; border-radius:99px; background:#edf1e9; overflow:hidden; margin-top:4px; }
.dept-gender-split-male { background:#386FA4; height:100%; }
.dept-gender-split-female { background:#E94F37; height:100%; }
.dept-gender-split-other { background:#44BBA4; height:100%; }
.dept-gender-num { font-weight:700; text-align:right; white-space:nowrap; }
.dept-gender-num--male { color:#386FA4; }
.dept-gender-num--female { color:#E94F37; }
.dept-gender-num--other { color:#287f65; }
.dept-gender-num--total { color:#294306; font-weight:800; }
.dept-gender-pct { font-size:.66rem; font-weight:500; color:#8b9685; margin-left:2px; }
</style>

<div class="row g-3 mb-3">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header">
                <div>
                    <h6><i class="fas fa-venus-mars me-2" style="color:#294306;"></i>Gender Count by Department</h6>
                    <div class="small text-muted mt-1">Active male and female employees across every department</div>
                </div>
                <div class="dept-gender-badges">
                    <span class="dept-gender-pill dept-gender-pill--male"><i class="fas fa-mars me-1" aria-hidden="true"></i>Male: <?php echo number_format($deptGenderTotalMale); ?></span>
                    <span class="dept-gender-pill dept-gender-pill--female"><i class="fas fa-venus me-1" aria-hidden="true"></i>Female: <?php echo number_format($deptGenderTotalFemale); ?></span>
                    <?php if ($deptGenderHasOther): ?>
                    <span class="dept-gender-pill dept-gender-pill--other">Other/N/A: <?php echo number_format($deptGenderOtherCombined); ?></span>
                    <?php endif; ?>
                    <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format(count($deptGenderRows)); ?> departments</span>
                </div>
            </div>
            <div class="cc-body">
                <?php if (empty($deptGenderRows)): ?>
                <div class="empty-state" style="padding:36px 0;">
                    <i class="fas fa-sitemap" style="color:#ddd;font-size:1.6rem;"></i>
                    <div class="mt-2 text-muted small">No department headcount data available.</div>
                </div>
                <?php else: ?>
                <div class="row g-3 align-items-stretch">
                    <div class="col-12 col-xl-7">
                        <div class="chart-wrap" style="height:340px;">
                            <canvas id="deptGenderChart" aria-label="Male and female employee count per department"></canvas>
                        </div>
                    </div>
                    <div class="col-12 col-xl-5">
                        <div class="dept-gender-table-wrap">
                            <table class="table table-sm table-hover align-middle dept-gender-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Department</th>
                                        <th scope="col" class="text-end">Male</th>
                                        <th scope="col" class="text-end">Female</th>
                                        <?php if ($deptGenderHasOther): ?>
                                        <th scope="col" class="text-end">Other / N/A</th>
                                        <?php endif; ?>
                                        <th scope="col" class="text-end">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($deptGenderRows as $dgRow):
                                        $dgTotal  = $dgRow['total_count'];
                                        $dgMale   = $dgRow['male_count'];
                                        $dgFemale = $dgRow['female_count'];
                                        $dgOther  = $dgRow['other_count'] + $dgRow['unspecified_count'];
                                        $dgMaleW  = $dgTotal > 0 ? round($dgMale / $dgTotal * 100, 1) : 0;
                                        $dgFemW   = $dgTotal > 0 ? round($dgFemale / $dgTotal * 100, 1) : 0;
                                        $dgOthW   = $dgTotal > 0 ? max(0, round(100 - $dgMaleW - $dgFemW, 1)) : 0;
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="dept-gender-name"><?php echo e($dgRow['department_name']); ?></div>
                                            <div class="dept-gender-split" aria-hidden="true">
                                                <?php if ($dgMaleW > 0): ?><span class="dept-gender-split-male" style="width:<?php echo $dgMaleW; ?>%;"></span><?php endif; ?>
                                                <?php if ($dgFemW > 0): ?><span class="dept-gender-split-female" style="width:<?php echo $dgFemW; ?>%;"></span><?php endif; ?>
                                                <?php if ($dgOthW > 0): ?><span class="dept-gender-split-other" style="width:<?php echo $dgOthW; ?>%;"></span><?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="dept-gender-num dept-gender-num--male"><?php echo number_format($dgMale); ?></td>
                                        <td class="dept-gender-num dept-gender-num--female"><?php echo number_format($dgFemale); ?></td>
                                        <?php if ($deptGenderHasOther): ?>
                                        <td class="dept-gender-num dept-gender-num--other"><?php echo number_format($dgOther); ?></td>
                                        <?php endif; ?>
                                        <td class="dept-gender-num dept-gender-num--total"><?php echo number_format($dgTotal); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td>Total</td>
                                        <td class="dept-gender-num dept-gender-num--male"><?php echo number_format($deptGenderTotalMale); ?></td>
                                        <td class="dept-gender-num dept-gender-num--female"><?php echo number_format($deptGenderTotalFemale); ?></td>
                                        <?php if ($deptGenderHasOther): ?>
                                        <td class="dept-gender-num dept-gender-num--other"><?php echo number_format($deptGenderOtherCombined); ?></td>
                                        <?php endif; ?>
                                        <td class="dept-gender-num dept-gender-num--total"><?php echo number_format($deptGenderGrandTotal); ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($deptGenderRows)): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const deptGenderCanvas = document.getElementById('deptGenderChart');
    if (!deptGenderCanvas || typeof Chart === 'undefined') return;

    const deptGenderRows = <?php echo json_encode($deptGenderRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    const hasOtherGender = <?php echo $deptGenderHasOther ? 'true' : 'false'; ?>;
    const datasets = [
        {
            label: 'Male',
            data: deptGenderRows.map(row => row.male_count),
            backgroundColor: '#386FA4',
            borderRadius: 4,
            maxBarThickness: 22
        },
        {
            label: 'Female',
            data: deptGenderRows.map(row => row.female_count),
            backgroundColor: '#E94F37',
            borderRadius: 4,
            maxBarThickness: 22
        }
    ];
    if (hasOtherGender) {
        datasets.push({
            label: 'Other / Unspecified',
            data: deptGenderRows.map(row => row.other_count + row.unspecified_count),
            backgroundColor: '#44BBA4',
            borderRadius: 4,
            maxBarThickness: 22
        });
    }

    const deptGenderChart = new Chart(deptGenderCanvas, {
        type: 'bar',
        data: {
            labels: deptGenderRows.map(row => row.department_name),
            datasets: datasets
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: {
                        autoSkip: window.innerWidth < 640,
                        maxRotation: 45,
                        minRotation: 0,
                        color: '#555',
                        font: { size: 10, weight: 600 }
                    }
                },
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0, color: '#888' },
                    grid: { color: 'rgba(0,0,0,.04)' }
                }
            },
            plugins: {
                legend: { position: 'top', labels: { boxWidth: 12, font: { weight: 600 } } },
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            const row = deptGenderRows[ctx.dataIndex];
                            const total = row ? row.total_count : 0;
                            const val = ctx.parsed.y || 0;
                            const pct = total > 0 ? ((val / total) * 100).toFixed(1) : '0.0';
                            return ` ${ctx.dataset.label}: ${val} (${pct}%)`;
                        },
                        footer: function (items) {
                            if (!items.length) return '';
                            const row = deptGenderRows[items[0].dataIndex];
                            return row ? `Total: ${row.total_count} employee${row.total_count === 1 ? '' : 's'}` : '';
                        }
                    }
                }
            }
        }
    });

    document.getElementById('demographics-tab')?.addEventListener('shown.bs.tab', function () {
        deptGenderChart.resize();
    });
});
</script>
<?php endif; ?>
