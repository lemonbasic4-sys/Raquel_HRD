<?php
// Shared organization-wide demographics for HR Manager and HR Supervisor.
$workforce_groups = [];
$group_queries = [
    'Department' => [
        'sql' => "SELECT COALESCE(d.department_name, 'Unassigned') AS name, COUNT(*) AS cnt
                  FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id
                  WHERE e.is_active = 1 AND e.deleted_at IS NULL
                  GROUP BY d.department_id, d.department_name ORDER BY cnt DESC, name",
        'color' => '#294306',
    ],
    'Branch' => [
        'sql' => "SELECT COALESCE(b.branch_name, 'Unassigned') AS name, COUNT(*) AS cnt
                  FROM employees e LEFT JOIN branches b ON b.branch_id = e.branch_id
                  WHERE e.is_active = 1 AND e.deleted_at IS NULL
                  GROUP BY b.branch_id, b.branch_name ORDER BY cnt DESC, name",
        'color' => '#BD9414',
    ],
    'Rank / Position Level' => [
        'sql' => "SELECT COALESCE(rc.rank_name, 'Unassigned') AS name, COUNT(*) AS cnt
                  FROM employees e LEFT JOIN rank_categories rc ON rc.rank_category_id = e.rank_category_id
                  WHERE e.is_active = 1 AND e.deleted_at IS NULL
                  GROUP BY rc.rank_category_id, rc.rank_name ORDER BY cnt DESC, name",
        'color' => '#287f65',
    ],
];
foreach ($group_queries as $title => $definition) {
    $result = $conn->query($definition['sql']);
    $workforce_groups[$title] = [
        'rows' => $result ? $result->fetch_all(MYSQLI_ASSOC) : [],
        'color' => $definition['color'],
    ];
}

?>
<style>
.workforce-insight-list { max-height:310px; overflow-y:auto; }
.workforce-insight-row { display:grid; grid-template-columns:minmax(110px, 1fr) minmax(60px, 1.2fr) 32px; gap:.55rem; align-items:center; margin:.55rem 0; font-size:.75rem; }
.workforce-insight-name { overflow-wrap:anywhere; }
.workforce-insight-track { height:9px; border-radius:20px; background:#edf1e9; overflow:hidden; }
.workforce-insight-fill { height:100%; border-radius:20px; }
.workforce-insight-count { text-align:right; font-weight:700; }
</style>
<div class="row g-3 mb-3">
    <?php foreach ($workforce_groups as $title => $group):
        $rows = $group['rows'];
        $max_count = $rows ? max(array_column($rows, 'cnt')) : 0;
    ?>
    <div class="col-lg-4">
        <div class="chart-card h-100">
            <div class="cc-header"><h6 class="mb-0"><?php echo e('Headcount by ' . $title); ?></h6></div>
            <div class="cc-body">
                <?php if (!$rows): ?>
                    <div class="text-muted small">No active employees found.</div>
                <?php else: ?>
                    <div class="workforce-insight-list">
                    <?php foreach ($rows as $row): ?>
                        <div class="workforce-insight-row">
                            <span class="workforce-insight-name" title="<?php echo e($row['name']); ?>"><?php echo e($row['name']); ?></span>
                            <div class="workforce-insight-track"><div class="workforce-insight-fill" style="width:<?php echo $max_count > 0 ? round((int)$row['cnt'] / $max_count * 100) : 0; ?>%;background:<?php echo $group['color']; ?>;"></div></div>
                            <span class="workforce-insight-count"><?php echo number_format((int)$row['cnt']); ?></span>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
