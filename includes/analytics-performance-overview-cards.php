<div class="row g-3 mb-3">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header">
                <h6><i class="fas fa-chart-bar me-2" style="color:#294306;"></i>Performance Rating Overview</h6>
            </div>
            <div class="cc-body">
                <?php $historical_total = array_sum($perf_dist); $snapshot_total = array_sum($latest_rating_snapshot); ?>
                <p class="small text-muted mb-3">Finalized evaluations in the selected group. Historical counts include every result; latest counts include one result per employee. Both include employees with an existing profile.</p>
                <div class="row g-2 mb-2 small fw-semibold text-muted">
                    <div class="col-12 col-md-4">Rating</div>
                    <div class="col-6 col-md-4">All Evaluations <span class="fw-normal">(<?php echo number_format($historical_total); ?> records)</span></div>
                    <div class="col-6 col-md-4">Latest per Employee <span class="fw-normal">(<?php echo number_format($snapshot_total); ?> employees)</span></div>
                </div>
                <?php foreach ([
                    ['Outstanding', '#28a745'],
                    ['Exceeds Expectations', '#17a2b8'],
                    ['Meets Expectations', '#d5a600'],
                    ['Needs Improvement', '#dc3545']
                ] as [$level, $color]):
                    $historical_count = $perf_dist[$level];
                    $latest_count = $latest_rating_snapshot[$level];
                    $historical_percent = $historical_total ? $historical_count / $historical_total * 100 : 0;
                    $latest_percent = $snapshot_total ? $latest_count / $snapshot_total * 100 : 0;
                ?>
                <div class="row g-2 align-items-center py-2 border-top">
                    <div class="col-12 col-md-4 small fw-semibold"><?php echo e($level); ?></div>
                    <?php foreach ([
                        ['All Evaluations', $historical_count, $historical_percent],
                        ['Latest per Employee', $latest_count, $latest_percent]
                    ] as [$basis, $count, $percent]): ?>
                    <div class="col-6 col-md-4">
                        <div class="d-flex justify-content-between gap-2 small mb-1">
                            <span><?php echo number_format($count); ?></span>
                            <span class="text-muted"><?php echo number_format($percent, 1); ?>%</span>
                        </div>
                        <div class="progress" style="height:10px;" role="progressbar" aria-label="<?php echo e($level . ' - ' . $basis); ?>" aria-valuenow="<?php echo number_format($percent, 1, '.', ''); ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar" style="width:<?php echo number_format($percent, 1, '.', ''); ?>%;background:<?php echo $color; ?>;"></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
                <?php if ($historical_total === 0): ?><p class="small text-muted mt-3 mb-0">No finalized evaluations yet.</p><?php endif; ?>
            </div>
        </div>
    </div>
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
