<style>
.education-level-button { background:transparent; cursor:pointer; border-radius:7px; }
.education-level-button:hover, .education-level-button:focus-visible { background:#f2f7ed; outline:2px solid #b8d3a8; outline-offset:2px; }
</style>
<div class="modal fade" id="educationEmployeesModal" tabindex="-1" aria-labelledby="educationEmployeesTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="educationEmployeesTitle">Educational Attainment</h5>
                    <div class="text-muted small">Highest recorded level for each employee. A level does not imply graduation.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead><tr><th>Employee</th><th>School</th><th>Degree / Course</th><th>Highest Level / Units</th><th>Year Graduated</th></tr></thead>
                        <tbody>
                        <?php foreach ($demo_education_people as $person): ?>
                        <tr data-education-level="<?php echo e($person['education_level']); ?>">
                            <td><strong><?php echo e(trim($person['last_name'] . ', ' . $person['first_name'])); ?></strong><br><small class="text-muted"><?php echo e($person['employee_code'] ?: 'No employee ID'); ?></small></td>
                            <td><?php echo e($person['school_name'] ?: 'Not recorded'); ?></td>
                            <td><?php echo e($person['degree_course'] ?: 'Not recorded'); ?></td>
                            <td><?php echo e($person['highest_level_units'] ?: 'Not recorded'); ?></td>
                            <td><?php echo e($person['year_graduated'] ?: 'Not recorded'); ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
document.getElementById('educationEmployeesModal')?.addEventListener('show.bs.modal', function (event) {
    const level = event.relatedTarget?.dataset.educationLevel || '';
    const label = event.relatedTarget?.dataset.educationLabel || level;
    this.querySelector('#educationEmployeesTitle').textContent = label + ' — Employees';
    this.querySelectorAll('tbody tr[data-education-level]').forEach(row => {
        row.hidden = row.dataset.educationLevel !== level;
    });
});
</script>
