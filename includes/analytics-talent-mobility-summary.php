<div class="chart-card mb-3">
    <div class="cc-header">
        <h6><i class="fas fa-route me-2" style="color:#294306;"></i>Applied Mobility Summary</h6>
        <span class="badge bg-light text-muted"><?php echo e($mobility_period_label); ?></span>
    </div>
    <div class="cc-body">
        <form method="get" action="analytics.php" class="d-flex flex-wrap align-items-end gap-2 mb-3">
            <input type="hidden" name="tab" value="mobility">
            <input type="hidden" name="cohort" value="<?php echo e($cohort); ?>">
            <?php $selected_mobility_employee = filter_input(INPUT_GET, 'movement_employee', FILTER_VALIDATE_INT); ?>
            <?php if ($selected_mobility_employee): ?><input type="hidden" name="movement_employee" value="<?php echo (int)$selected_mobility_employee; ?>"><?php endif; ?>
            <label class="form-label mb-0 small fw-semibold" for="mobilityPeriod">Period
                <select class="form-select form-select-sm mt-1" id="mobilityPeriod" name="mobility_period">
                    <option value="6m" <?php echo $mobility_period === '6m' ? 'selected' : ''; ?>>Last 6 months</option>
                    <option value="12m" <?php echo $mobility_period === '12m' ? 'selected' : ''; ?>>Last 12 months</option>
                    <option value="all" <?php echo $mobility_period === 'all' ? 'selected' : ''; ?>>All time</option>
                </select>
            </label>
            <button class="btn btn-success btn-sm" type="submit">Apply</button>
        </form>
        <p class="small text-muted mb-3">Approved and applied Career Movements plus applied promotions from Succession Planning. Matching legacy promotion records are counted once.</p>
        <div class="row g-2 text-center">
            <?php foreach ([
                ['Employees Moved', $movement_summary['employees']],
                ['Promotions', $movement_summary['Promotion']],
                ['Transfers', $movement_summary['Transfer']],
                ['Other Movements', $movement_summary['Demotion'] + $movement_summary['Role Change']]
            ] as [$label, $count]): ?>
            <div class="col-6 col-xl-3">
                <div class="rounded-3 p-3 h-100" style="background:#f3f7ef;">
                    <div class="fs-4 fw-bold" style="color:#294306;"><?php echo number_format($count); ?></div>
                    <div class="small fw-semibold"><?php echo e($label); ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
