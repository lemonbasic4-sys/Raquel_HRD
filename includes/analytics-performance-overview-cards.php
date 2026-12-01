<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="chart-card h-100">
            <div class="cc-header">
                <h6><i class="fas fa-arrow-trend-up me-2" style="color:#294306;"></i>Performance Movement</h6>
                <span class="badge bg-light text-muted"><?php echo number_format($performance_movement['comparable']); ?> employees compared</span>
            </div>
            <div class="cc-body">
                <p class="small text-muted mb-3">Each employee's latest finalized score versus their previous finalized score in the selected evaluation group.</p>
                <div class="row g-2 text-center">
                    <?php foreach ([
                        ['Improved', 'improved', '#166534', '#e9f6eb'],
                        ['Unchanged', 'unchanged', '#5b6470', '#f0f2f4'],
                        ['Declined', 'declined', '#a53732', '#fff0ed']
                    ] as [$label, $key, $color, $background]): ?>
                    <div class="col-4">
                        <div class="rounded-3 p-3 h-100" style="background:<?php echo $background; ?>;">
                            <div class="fw-bold fs-4" style="color:<?php echo $color; ?>;"><?php echo number_format($performance_movement[$key]); ?></div>
                            <div class="small fw-semibold" style="color:<?php echo $color; ?>;"><?php echo $label; ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($performance_movement['comparable'] === 0): ?>
                <p class="small text-muted mt-3 mb-0">Two finalized evaluations per employee are needed for this comparison.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="chart-card h-100">
            <div class="cc-header">
                <h6><i class="fas fa-arrow-trend-down me-2" style="color:#a53732;"></i>Largest Score Declines</h6>
                <span class="badge bg-light text-muted"><?php echo number_format(count($declining_employees)); ?> employees</span>
            </div>
            <div class="cc-body">
                <p class="small text-muted mb-3">Largest drops from each employee's previous finalized score in the selected evaluation group. Showing five employees.</p>
                <?php if (!$declining_employees): ?>
                <div class="text-muted small">No score declines among employees with two finalized evaluations.</div>
                <?php else: ?>
                <?php foreach (array_slice($declining_employees, 0, 5) as $person): ?>
                <div class="d-flex justify-content-between align-items-center gap-2 py-2 border-bottom">
                    <div class="text-truncate">
                        <div class="fw-semibold text-truncate"><?php echo e($person['employee_name']); ?></div>
                        <div class="small text-muted"><?php echo $person['latest_date'] ? date('M j, Y', strtotime($person['latest_date'])) : 'Date unavailable'; ?></div>
                    </div>
                    <span class="fw-bold text-nowrap" style="color:#a53732;"><?php echo number_format((float)$person['score_change'], 2); ?> points</span>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
