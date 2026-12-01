<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="chart-card h-100">
            <div class="cc-header"><h6><i class="fas fa-trophy me-2" style="color:#BD9414;"></i>Top Branch by Latest Employee Scores</h6></div>
            <div class="cc-body">
                <?php if ($branch_data): ?>
                <p class="small text-muted mb-3">Top five branches by average latest finalized score per employee in the selected evaluation group.</p>
                <?php foreach (array_slice($branch_data, 0, 5) as $index => $branch): ?>
                <div class="d-flex justify-content-between gap-2 small fw-semibold mb-1">
                    <span class="text-truncate"><?php echo $index + 1; ?>. <?php echo e($branch['label']); ?></span>
                    <span class="text-nowrap"><?php echo number_format($branch['value'], 2); ?> / 4</span>
                </div>
                <div class="progress mb-1" style="height:8px;">
                    <div class="progress-bar" style="width:<?php echo number_format(min(100, max(0, $branch['value'] / 4 * 100)), 1, '.', ''); ?>%;background:#294306;"></div>
                </div>
                <div class="small text-muted mb-3"><?php echo number_format($branch['count']); ?> employees with a latest result</div>
                <?php endforeach; ?>
                <?php else: ?>
                <div class="small text-muted">No branch performance results yet.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <!-- Employment Status Distribution -->
    <div class="col-lg-6">
        <div class="chart-card h-100">
            <div class="cc-header">
                <h6><i class="fas fa-id-badge me-2" style="color:#294306;"></i>Employment Status Distribution</h6>
                <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format($demo_active_total); ?> employees</span>
            </div>
            <div class="cc-body">
                <div class="demo-emp-wrap">
                    <div style="position:relative;width:170px;height:170px;margin:0 auto 12px;">
                        <canvas id="demoEmpStatusChart"></canvas>
                        <div class="demo-donut-center">
                            <div class="demo-donut-val"><?php echo number_format($demo_active_total); ?></div>
                            <div class="demo-donut-lbl">Total</div>
                        </div>
                    </div>
                    <?php
                    $empStatusColors = ['Regular'=>'#294306','Probationary'=>'#BD9414','Trainee'=>'#2E86AB','Project Based'=>'#F18F01','OJT'=>'#E94F37'];
                    foreach ($demo_emp_status as $es):
                        $esColor = $empStatusColors[$es['employment_status']] ?? '#888';
                        $esPct   = $demo_active_total > 0 ? number_format($es['cnt']/$demo_active_total*100,1) : 0;
                    ?>
                    <div class="demo-empst-row">
                        <span class="demo-empst-dot" style="background:<?php echo $esColor; ?>;"></span>
                        <span class="demo-empst-name"><?php echo e($es['employment_status']); ?></span>
                        <span class="demo-empst-cnt"><?php echo number_format($es['cnt']); ?></span>
                        <span class="demo-empst-pct"><?php echo $esPct; ?>%</span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

</div>
