<nav class="nav nav-tabs mb-3" aria-label="Access management">
    <?php foreach (['staff-access.php' => 'HR Staff Access', 'consolidation-access.php' => 'Consolidation for Other Roles'] as $accessPage => $accessLabel): ?>
        <a class="nav-link<?= $current_page === $accessPage ? ' active' : '' ?>"
           href="<?= BASE_URL ?>/admin/<?= $accessPage ?>"
           <?= $current_page === $accessPage ? 'aria-current="page"' : '' ?>><?= $accessLabel ?></a>
    <?php endforeach; ?>
</nav>
