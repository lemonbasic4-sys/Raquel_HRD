<div class="page-hero fadeup mb-3">
    <h6 class="text-white fw-bold mb-3">Evaluation Summary</h6>
    <!-- Stat Cards -->
    <div class="row g-3 analytics-stats analytics-performance-stats">
        <div class="col-6 col-lg-4">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo number_format($total_evals); ?></div>
                        <div class="stat-label">Finalized Evaluations</div>
                        <div class="small text-white-50 mt-1">All records in selected group</div>
                    </div>
                    <i class="fas fa-file-alt stat-icon text-white-50"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-4">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo number_format($avg_score, 2); ?></div>
                        <div class="stat-label">Average Score</div>
                        <div class="small text-white-50 mt-1">All finalized evaluations</div>
                    </div>
                    <i class="fas fa-chart-line stat-icon" style="color:#BD9414;"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-4">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo number_format($outstanding); ?></div>
                        <div class="stat-label">Outstanding Evaluations</div>
                        <div class="small text-white-50 mt-1">All records in selected group</div>
                    </div>
                    <i class="fas fa-star stat-icon" style="color:#BD9414;"></i>
                </div>
            </div>
        </div>
    </div>
</div>
