<div class="row g-3 mb-3">
    <!-- Evaluation Status Process Progress -->
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header">
                <h6><i class="fas fa-tasks me-2" style="color:#294306;"></i>Evaluation Cycle Lifecycle Progress</h6>
                <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo date('Y'); ?> evaluation period</span>
            </div>
            <div class="cc-body">
                <?php if (empty($status_dist)): ?>
                <div class="empty-state"><i class="fas fa-clock" style="color:#ddd;"></i><div>No status data yet.</div></div>
                <?php else: ?>
                <div class="chart-wrap" style="height:250px;">
                    <canvas id="lifecycleChart"></canvas>
                </div>
                <!-- Color Legend mapping -->
                <div class="d-flex flex-wrap gap-2 justify-content-center mt-3" style="max-height:100px; overflow-y:auto; padding-top:5px;">
                    <?php
                    $status_colors = [
                        'Draft' => '#6c757d',
                        'Pending Self-Rating' => '#17a2b8',
                        'Pending Supervisor' => '#ffc107',
                        'Pending HR Consolidation' => '#fd7e14',
                        'Pending Manager' => '#007bff',
                        'Supervisor Confirmed' => '#28a745',
                        'Approved' => '#294306',
                        'Rejected' => '#dc3545',
                        'Returned' => '#e83e8c'
                    ];
                    foreach ($status_dist as $st => $cnt): 
                        $col = $status_colors[$st] ?? '#888';
                    ?>
                    <span style="display:inline-flex;align-items:center;gap:5px;font-size:.72rem;font-weight:600;color:#555;">
                        <span style="width:10px;height:10px;border-radius:50%;background:<?php echo $col; ?>;display:inline-block;flex-shrink:0;"></span>
                        <?php echo e($st); ?> <span style="color:#aaa;">(<?php echo $cnt; ?>)</span>
                    </span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>
