<?php require_once __DIR__ . '/modal-pop-animation.php'; ?>
<?php if (!$archiveView && in_array($_SESSION['role'], ['HR Supervisor','HR Manager'], true)): ?>
<div class="modal fade pop-animated-modal" id="deletionRequestModal" tabindex="-1" aria-labelledby="deletionRequestTitle">
    <div class="modal-dialog modal-dialog-centered"><form class="modal-content" method="post" action="<?= BASE_URL ?>/employee-record-action.php">
        <?= csrfField() ?>
        <input type="hidden" name="employee_id">
        <input type="hidden" name="action" value="request">
        <div class="modal-header"><h5 class="modal-title" id="deletionRequestTitle">Request Employee Deletion</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <p>Request permanent deletion of <strong data-employee-name></strong>?</p>
            <p class="mb-0 text-muted">The <?= $_SESSION['role'] === 'HR Supervisor' ? 'HR Manager' : 'HR Supervisor' ?> must approve this request before the record can be deleted.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Submit Request</button></div>
    </form></div>
</div>
<script>
document.getElementById('deletionRequestModal').addEventListener('show.bs.modal', event => {
    const employee = event.relatedTarget.dataset;
    event.currentTarget.querySelector('[name="employee_id"]').value = employee.employeeId;
    event.currentTarget.querySelector('[data-employee-name]').textContent = employee.employeeName;
});
</script>
<?php endif; ?>
<div class="modal fade pop-animated-modal" id="archivePendingModal" tabindex="-1" aria-labelledby="archivePendingTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="archivePendingTitle">Pending work</h5><button class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body"><strong data-archive-name></strong><p>Review these items before blocking portal access.</p><ul id="archiveWork"></ul></div>
        <div class="modal-footer"><button class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="archiveContinue">Continue</button></div>
    </div></div>
</div>
<div class="modal fade pop-animated-modal" id="archiveRecordModal" tabindex="-1" aria-labelledby="archiveRecordTitle">
    <div class="modal-dialog modal-dialog-centered"><form class="modal-content" method="post" action="<?= BASE_URL ?>/employee-record-action.php" id="archiveRecordForm">
        <?= csrfField() ?>
        <input type="hidden" name="employee_id"><input type="hidden" name="review_token">
        <input type="hidden" name="archive_view" value="<?= (int)$archiveView ?>">
        <input type="hidden" name="action" value="<?= $archiveView ? 'restore' : 'archive' ?>">
        <div class="modal-header"><h5 class="modal-title" id="archiveRecordTitle"><?= $archiveView ? 'Restore Employee' : 'Archive Employee' ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body"><strong data-archive-name></strong>
            <p class="mt-2"><?= $archiveView ? 'Return this profile to All Employees? Linked accounts stay blocked until an administrator assigns a new password.' : 'Employee records will be retained. Linked portal accounts and existing sessions will be blocked.' ?></p>
            <ul id="archiveAccounts"></ul>
            <?php if (!$archiveView): ?><label for="archiveReason" class="form-label">Reason for archiving</label><textarea class="form-control" id="archiveReason" name="reason" required maxlength="500" rows="3"></textarea><?php endif; ?>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><?= $archiveView ? 'Restore Employee' : 'Archive Employee' ?></button></div>
    </form></div>
</div>
<script>
(() => {
    const form = document.getElementById('archiveRecordForm');
    const confirmation = document.getElementById('archiveRecordModal');
    const pending = document.getElementById('archivePendingModal');
    function list(id, items) {
        document.getElementById(id).replaceChildren(...items.map(text => {
            const li = document.createElement('li');
            li.textContent = text;
            return li;
        }));
    }
    let latest = 0;
    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-archive-employee]');
        if (!button) return;
        const attempt = ++latest;
        const data = new FormData(form);
        data.set('action','preview');
        data.set('employee_id',button.dataset.archiveEmployee);
        try {
            const response = await fetch(form.getAttribute('action'),{method:'POST',body:data});
            const info = await response.json();
            if (attempt !== latest) return;
            if (!response.ok || info.archived !== (form.elements.action.value === 'restore')) throw new Error();
            form.reset();
            form.elements.employee_id.value = button.dataset.archiveEmployee;
            form.elements.review_token.value = info.token;
            document.querySelectorAll('[data-archive-name]').forEach(el => el.textContent = info.identity);
            list('archiveWork',info.work);
            list('archiveAccounts',info.accounts.length ? info.accounts : ['No linked portal accounts']);
            bootstrap.Modal.getOrCreateInstance(info.work.length ? pending : confirmation).show();
        } catch {
            if (attempt === latest) alert('Unable to load current employee details. Refresh the page and try again.');
        }
    });
    document.getElementById('archiveContinue').addEventListener('click', () => {
        pending.addEventListener('hidden.bs.modal', () => bootstrap.Modal.getOrCreateInstance(confirmation).show(), {once:true});
        bootstrap.Modal.getOrCreateInstance(pending).hide();
    });
})();
</script>
